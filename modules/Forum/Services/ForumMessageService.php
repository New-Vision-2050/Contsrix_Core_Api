<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Forum\Enums\ForumMemberRole;
use Modules\Forum\Enums\ForumMessageType;
use Modules\Forum\Events\ForumGroupActivity;
use Modules\Forum\Mail\ForumMessageMail;
use Modules\Forum\Events\ForumMessageCreated;
use Modules\Forum\Events\ForumMessageDeleted;
use Modules\Forum\Events\ForumMessageReacted;
use Modules\Forum\Events\ForumMessageUpdated;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMessage;
use Modules\Forum\Models\ForumPollVote;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\Shared\Media\Services\FileUploadService;
use Modules\User\Models\User;

class ForumMessageService
{
    public function __construct(
        private ForumAccessService $access,
        private ForumGroupService $groups,
        private ForumPushNotificationService $push,
        private FileUploadService $fileUploadService,
    ) {}

    /**
     * @return array{messages: Collection<int, ForumMessage>, has_more: bool}
     */
    public function list(ForumGroup $group, ?string $beforeId, int $limit): array
    {
        $query = ForumMessage::query()
            ->where('group_id', $group->id)
            ->visible()
            ->with(['sender.companyUser.media', 'media', 'group:id,forum_id,allow_reactions', 'replyTo.sender.companyUser.media', 'reactions', 'poll.options', 'poll.votes'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($beforeId !== null) {
            $before = ForumMessage::query()->where('group_id', $group->id)->find($beforeId);
            if ($before !== null) {
                $query->where(function ($q) use ($before) {
                    $q->where('created_at', '<', $before->created_at)
                        ->orWhere(function ($q) use ($before) {
                            $q->where('created_at', $before->created_at)->where('id', '<', $before->id);
                        });
                });
            }
        }

        $messages = $query->limit($limit + 1)->get();
        $hasMore = $messages->count() > $limit;

        return [
            'messages' => $messages->take($limit)->reverse()->values(),
            'has_more' => $hasMore,
        ];
    }

    public function send(
        ForumGroup $group,
        User $user,
        ForumMessageType $type,
        ?string $body,
        array $attachments,
        ?int $durationSeconds,
        ?string $replyToId = null,
        array $mentionIds = [],
        ?\DateTimeInterface $scheduledFor = null,
        array $pollOptions = [],
    ): ForumMessage {
        $member = $this->access->membership($group, $user);

        abort_unless($this->access->canSend($group, $user, $member), 403, __('forum::forum.cannot_send'));
        if ($type === ForumMessageType::POLL) {
            abort_unless((bool) ($group->allow_polls ?? true), 403, __('forum::forum.polls_disabled'));
            abort_if(count($pollOptions) < 2, 422, __('forum::forum.poll_options'));
        } else {
            abort_unless(
                in_array($type->value, $this->access->allowedTypes($group, $user, $member), true),
                403,
                __('forum::forum.type_not_allowed'),
            );
        }

        $pendingAt = $scheduledFor !== null ? \Illuminate\Support\Carbon::parse($scheduledFor) : null;
        $pending = $pendingAt !== null && $pendingAt->isFuture();

        $reply = $this->replyTarget($group, $replyToId);

        $message = ForumMessage::query()->create([
            'group_id' => $group->id,
            'sender_id' => $user->id,
            'reply_to_id' => $reply?->id,
            'type' => $type->value,
            'body' => $body,
            'mentions' => $this->mentionPayload($group, $mentionIds),
            'duration_seconds' => $type === ForumMessageType::VOICE ? $durationSeconds : null,
            'scheduled_for' => $pending ? $pendingAt : null,
        ]);

        if ($type === ForumMessageType::POLL) {
            $poll = $message->poll()->create([]);
            foreach (array_values($pollOptions) as $position => $label) {
                $poll->options()->create([
                    'label' => $label,
                    'position' => $position,
                ]);
            }
        }

        if ($attachments !== []) {
            $this->fileUploadService->uploadFile(
                model: $message,
                file: $attachments,
                filePath: 'forum/messages',
                collectionName: ForumMessage::ATTACHMENT_COLLECTION,
                visibility: 'private',
            );
        }

        $message->setRelation('sender', $user);
        $message->setRelation('group', $group);
        $message->setRelation('replyTo', $reply);
        $message->load(['media', 'poll.options', 'poll.votes']);

        if ($pending) {
            return $message;
        }

        if ($member !== null) {
            $member->update(['last_read_at' => now()]);
        }

        $this->publish($group, $message, $user);

        return $message;
    }

    public function release(ForumMessage $message): void
    {
        $message->loadMissing(['sender', 'group']);
        if ($message->group === null || $message->sender === null || $message->cancelled_at !== null || $message->dispatched_at !== null) {
            return;
        }

        $updated = ForumMessage::query()
            ->whereKey($message->id)
            ->whereNull('dispatched_at')
            ->whereNull('cancelled_at')
            ->update(['dispatched_at' => now()]);
        if ($updated === 0) {
            return;
        }

        $message->refresh();
        $this->publish($message->group, $message, $message->sender);
    }

    public function pin(ForumGroup $group, ForumMessage $message, User $user): ForumMessage
    {
        $member = $this->access->membership($group, $user);
        abort_unless($this->access->canEditGroup($user, $group, $member), 403, __('forum::forum.only_admins'));
        abort_if($message->deleted_at !== null || $message->cancelled_at !== null, 422, __('forum::forum.cannot_edit'));

        if ($message->pinned_at === null) {
            $limit = max(1, (int) ($group->max_pins ?? 3));
            $count = ForumMessage::query()
                ->where('group_id', $group->id)
                ->whereNotNull('pinned_at')
                ->whereNull('deleted_at')
                ->count();
            abort_if($count >= $limit, 422, __('forum::forum.pin_limit', ['max' => $limit]));
            $message->update(['pinned_at' => now(), 'pinned_by' => $user->id]);
        }

        $message->setRelation('group', $group);

        return $this->broadcastUpdate($message);
    }

    public function unpin(ForumGroup $group, ForumMessage $message, User $user): ForumMessage
    {
        $member = $this->access->membership($group, $user);
        abort_unless($this->access->canEditGroup($user, $group, $member), 403, __('forum::forum.only_admins'));
        $message->update(['pinned_at' => null, 'pinned_by' => null]);
        $message->setRelation('group', $group);

        return $this->broadcastUpdate($message);
    }

    public function vote(ForumGroup $group, ForumMessage $message, User $user, string $optionId): ForumMessage
    {
        $member = $this->access->membership($group, $user);
        abort_unless($this->access->canView($group, $user, $member), 403, __('forum::forum.not_member'));
        abort_unless($message->type === ForumMessageType::POLL && $message->deleted_at === null, 422, __('forum::forum.poll_closed'));

        $poll = $message->poll()->with('options')->first();
        abort_if($poll === null, 422, __('forum::forum.poll_closed'));
        abort_if($poll->closes_at !== null && $poll->closes_at->isPast(), 422, __('forum::forum.poll_closed'));

        $option = $poll->options->first(fn ($item) => (string) $item->id === $optionId);
        abort_if($option === null, 422, __('forum::forum.poll_closed'));

        ForumPollVote::query()->updateOrCreate(
            ['poll_id' => $poll->id, 'user_id' => $user->id],
            ['option_id' => $option->id],
        );

        $message->setRelation('group', $group);

        return $this->broadcastUpdate($message);
    }

    public function cancelSchedule(ForumGroup $group, ForumMessage $message, User $user): ForumMessage
    {
        abort_unless((string) $message->sender_id === (string) $user->id, 403, __('forum::forum.cannot_edit'));
        abort_if($message->dispatched_at !== null || $message->scheduled_for === null, 422, __('forum::forum.schedule_closed'));
        $message->update(['cancelled_at' => now()]);
        $message->setRelation('group', $group);

        return $this->presentable($message);
    }

    /**
     * @param array<int, string> $mentionIds
     */
    public function edit(ForumMessage $message, User $user, string $body, array $mentionIds = []): ForumMessage
    {
        abort_unless(
            (string) $message->sender_id === (string) $user->id
                && $message->deleted_at === null
                && $message->type === ForumMessageType::TEXT,
            403,
            __('forum::forum.cannot_edit'),
        );

        $group = $message->relationLoaded('group') ? $message->group : $message->group()->first();

        $message->update([
            'body' => $body,
            'mentions' => $group !== null ? $this->mentionPayload($group, $mentionIds) : [],
            'edited_at' => now(),
        ]);

        return $this->broadcastUpdate($message);
    }

    public function delete(ForumMessage $message, User $user, bool $asModerator = false): ForumMessage
    {
        $group = $message->relationLoaded('group') ? $message->group : $message->group()->first();
        $allowed = $asModerator
            || (string) $message->sender_id === (string) $user->id
            || $this->access->isForumAdmin($user)
            || ($group !== null && $this->access->isForumManager($user, (string) ($group->forum_id ?? '')));

        abort_unless($allowed, 403, __('forum::forum.only_admins'));

        if ($message->deleted_at !== null) {
            return $this->presentable($message);
        }

        $message->clearMediaCollection(ForumMessage::ATTACHMENT_COLLECTION);
        $message->update([
            'body' => null,
            'deleted_at' => now(),
        ]);

        $message = $this->broadcastUpdate($message);
        $payload = ForumPresenter::message($message);

        event(new ForumMessageDeleted(
            (string) $message->group_id,
            (string) $message->id,
            $message->group?->forum_id !== null ? (string) $message->group->forum_id : null,
            $payload,
        ));

        return $message;
    }

    /**
     * Email the selected group messages from the actor's Constrix account.
     * Other authors of the selected messages are To. Mentions are CC.
     * Replying to your own message makes the mentions the To list.
     *
     * @param array<int, string> $messageIds
     * @param array<int, string> $mentionIds
     * @return array{subject: string, to: array<int, string>, cc: array<int, string>, message_ids: array<int, string>}
     */
    public function email(ForumGroup $group, User $actor, string $subject, string $body, array $messageIds, array $mentionIds): array
    {
        $messages = ForumMessage::query()
            ->where('group_id', $group->id)
            ->whereIn('id', $messageIds)
            ->with(['sender', 'media'])
            ->orderBy('created_at')
            ->get();

        if ($messages->count() !== count(array_unique($messageIds))) {
            throw ValidationException::withMessages([
                'message_ids' => [__('forum::forum.email_messages_missing')],
            ]);
        }

        $actorId = strtolower((string) $actor->id);
        $actorEmail = trim((string) $actor->email);
        $senderIds = $messages->pluck('sender_id')->map(fn ($id) => strtolower((string) $id))->all();
        $mentionIds = array_map(fn ($id) => strtolower((string) $id), $mentionIds);
        $emails = $this->emailsByUserId($group, array_merge($senderIds, $mentionIds, [$actorId]));
        if ($actorId !== '' && $actorEmail !== '' && ! isset($emails[$actorId])) {
            $emails[$actorId] = $actorEmail;
        }

        $to = [];
        foreach ($senderIds as $senderId) {
            $email = $emails[$senderId] ?? null;
            if ($email === null) {
                continue;
            }
            $to[strtolower($email)] = $email;
        }

        $cc = [];
        foreach ($mentionIds as $mentionId) {
            $email = $emails[(string) $mentionId] ?? null;
            if ($email === null) {
                continue;
            }
            $key = strtolower($email);
            if (isset($to[$key]) || isset($cc[$key])) {
                continue;
            }
            $cc[$key] = $email;
        }

        if ($to === [] && $cc !== []) {
            $to = $cc;
            $cc = [];
        }

        if ($to === []) {
            throw ValidationException::withMessages([
                'mentions' => [__('forum::forum.email_recipient_missing')],
            ]);
        }

        $quotes = $messages->map(function (ForumMessage $message) {
            $files = $message->deleted_at === null
                ? $message->getMedia(ForumMessage::ATTACHMENT_COLLECTION)
                    ->map(fn ($media) => $media->getFullUrl())
                    ->filter(fn ($url) => is_string($url) && $url !== '')
                    ->values()
                    ->all()
                : [];

            return [
                'sender' => (string) ($message->sender?->name ?? ''),
                'at' => $message->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?? '',
                'text' => ForumPresenter::preview($message),
                'files' => $files,
            ];
        })->all();

        try {
            $pending = Mail::to(array_values($to));
            if ($cc !== []) {
                $pending->cc(array_values($cc));
            }
            $pending->send(new ForumMessageMail(
                $subject,
                $body,
                (string) $actor->name,
                $actorEmail !== '' ? (string) $actor->email : null,
                $group->name,
                $quotes,
            ));
        } catch (\Throwable $exception) {
            Log::error('Forum message email failed', [
                'group_id' => (string) $group->id,
                'error' => $exception->getMessage(),
            ]);
            abort(502, __('forum::forum.email_failed'));
        }

        return [
            'subject' => $subject,
            'to' => array_values($to),
            'cc' => array_values($cc),
            'message_ids' => $messages->pluck('id')->map(fn ($id) => (string) $id)->all(),
        ];
    }

    /**
     * The mention id is forum_group_members.user_id, the same users.id the picker sends.
     *
     * @param array<int, string> $ids
     * @return array<string, string> lowercase user id => email
     */
    private function emailsByUserId(ForumGroup $group, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn ($id) => strtolower(trim((string) $id)),
            $ids,
        ), fn ($id) => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $members = ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->whereIn('user_id', $ids)
            ->with(['user.companyUser'])
            ->get();

        $emails = [];
        foreach ($members as $member) {
            $id = strtolower((string) $member->user_id);
            $email = trim((string) ($member->user?->email ?? ''));
            if ($email === '') {
                $email = trim((string) ($member->user?->companyUser?->email ?? ''));
            }
            if ($email === '' && $member->user?->global_company_user_id) {
                $email = trim((string) (CompanyUser::query()
                    ->withoutParentModel()
                    ->where('global_id', $member->user->global_company_user_id)
                    ->value('email') ?? ''));
            }
            if ($email !== '') {
                $emails[$id] = $email;
            }
        }

        $missing = array_values(array_diff($ids, array_keys($emails)));
        if ($missing !== []) {
            $rows = DB::table('users')->whereIn('id', $missing)->get(['id', 'email']);
            foreach ($rows as $row) {
                $email = trim((string) ($row->email ?? ''));
                if ($email !== '') {
                    $emails[strtolower((string) $row->id)] = $email;
                }
            }
        }

        return $emails;
    }

    /**
     * Keep only members of this group. The stored name is what the bubble highlights.
     *
     * @param array<int, string> $ids
     * @return array<int, array{id: string, name: string}>
     */
    private function mentionPayload(ForumGroup $group, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && $id !== '')));
        if ($ids === []) {
            return [];
        }

        return ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->whereIn('user_id', $ids)
            ->with('user:id,name')
            ->get()
            ->map(fn (ForumGroupMember $member) => [
                'id' => (string) $member->user_id,
                'name' => (string) ($member->user?->name ?? ''),
            ])
            ->filter(fn (array $row) => $row['name'] !== '')
            ->unique('id')
            ->values()
            ->all();
    }

    private function replyTarget(ForumGroup $group, ?string $replyToId): ?ForumMessage
    {
        if ($replyToId === null || $replyToId === '') {
            return null;
        }

        $reply = ForumMessage::query()
            ->where('group_id', $group->id)
            ->with('sender')
            ->find($replyToId);

        if ($reply === null) {
            throw ValidationException::withMessages([
                'reply_to_id' => [__('forum::forum.reply_missing')],
            ]);
        }

        return $reply;
    }

    /**
     * Members who opened the chat at or after this message. The author is not included.
     *
     * @return array{seen_count: int, readers: array<int, array{id: string, name: string|null, seen_at: string|null}>}
     */
    public function readers(ForumGroup $group, ForumMessage $message, User $viewer): array
    {
        $this->assertCanSeeMessageReaders($group, $message, $viewer);

        $members = ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->where('user_id', '!=', $message->sender_id)
            ->whereNotNull('last_read_at')
            ->where('last_read_at', '>=', $message->created_at)
            ->with('user:id,name')
            ->orderBy('last_read_at')
            ->get();

        $readers = $members->map(fn (ForumGroupMember $member) => [
            'id' => (string) $member->user_id,
            'name' => $member->user?->name,
            'seen_at' => $member->last_read_at?->toISOString(),
        ])->values()->all();

        return ['seen_count' => count($readers), 'readers' => $readers];
    }

    public function assertCanSeeMessageReaders(ForumGroup $group, ForumMessage $message, User $viewer): void
    {
        $isAuthor = strtolower((string) $message->sender_id) === strtolower((string) $viewer->id);
        $member = $this->access->membership($group, $viewer);
        $isGroupAdmin = $member?->role === ForumMemberRole::ADMIN;
        $isForumAdmin = $this->access->isForumManager($viewer, (string) ($group->forum_id ?? ''));

        abort_unless($isAuthor || $isGroupAdmin || $isForumAdmin, 403, __('forum::forum.readers_forbidden'));
    }

    public function forward(ForumGroup $source, ForumMessage $message, ForumGroup $target, User $user): ForumMessage
    {
        abort_unless((bool) ($source->allow_forward ?? true), 403, __('forum::forum.forward_disabled'));
        abort_if($message->deleted_at !== null || $message->type === ForumMessageType::POLL, 403, __('forum::forum.cannot_edit'));

        $member = $this->access->membership($target, $user);
        abort_unless($this->access->canSend($target, $user, $member), 403, __('forum::forum.cannot_send'));

        $type = $message->type instanceof ForumMessageType ? $message->type->value : (string) $message->type;
        abort_unless(
            in_array($type, $this->access->allowedTypes($target, $user, $member), true),
            403,
            __('forum::forum.type_not_allowed'),
        );

        $message->loadMissing('sender');
        $copy = ForumMessage::query()->create([
            'group_id' => $target->id,
            'sender_id' => $user->id,
            'type' => $type,
            'body' => $message->body,
            'mentions' => [],
            'duration_seconds' => $message->duration_seconds,
            'forwarded_from_name' => $message->sender?->name,
            'forwarded_from_group' => $source->name,
        ]);

        foreach ($message->getMedia(ForumMessage::ATTACHMENT_COLLECTION) as $media) {
            $media->copy($copy, ForumMessage::ATTACHMENT_COLLECTION);
        }

        $copy->setRelation('sender', $user);
        $copy->setRelation('group', $target);
        if ($member !== null) {
            $member->update(['last_read_at' => now()]);
        }

        $copy = $this->presentable($copy);
        $this->publish($target, $copy, $user);

        return $copy;
    }

    public function toggleReaction(ForumGroup $group, ForumMessage $message, User $user, string $emoji): ForumMessage
    {
        abort_unless((bool) ($group->allow_reactions ?? true), 403, __('forum::forum.reactions_disabled'));
        abort_if($message->deleted_at !== null, 403, __('forum::forum.cannot_edit'));

        $existing = $message->reactions()
            ->where('user_id', $user->id)
            ->where('emoji', $emoji)
            ->first();

        if ($existing !== null) {
            $existing->delete();
        } else {
            $message->reactions()->create([
                'user_id' => $user->id,
                'emoji' => $emoji,
            ]);
        }

        $message->setRelation('group', $group);

        return $this->broadcastReaction($message);
    }

    /**
     * A reaction updates the open chat only. It does not notify anyone
     * and it does not change unread counts.
     */
    private function broadcastReaction(ForumMessage $message): ForumMessage
    {
        $message = $this->presentable($message);
        $forumId = $message->group?->forum_id;

        event(new ForumMessageReacted(
            (string) $message->group_id,
            ForumPresenter::message($message),
            $forumId !== null ? (string) $forumId : null,
        ));

        return $message;
    }

    private function broadcastUpdate(ForumMessage $message): ForumMessage
    {
        $message = $this->presentable($message);
        $forumId = $message->group?->forum_id;

        event(new ForumMessageUpdated(
            (string) $message->group_id,
            ForumPresenter::message($message),
            $forumId !== null ? (string) $forumId : null,
        ));

        return $message;
    }

    /**
     * @return Collection<int, ForumMessage>
     */
    public function pins(ForumGroup $group): Collection
    {
        return ForumMessage::query()
            ->where('group_id', $group->id)
            ->whereNotNull('pinned_at')
            ->whereNull('deleted_at')
            ->with(['sender.companyUser.media', 'media', 'reactions', 'poll.options', 'poll.votes'])
            ->orderByDesc('pinned_at')
            ->get();
    }

    /**
     * @return Collection<int, ForumMessage>
     */
    public function scheduled(ForumGroup $group, User $user): Collection
    {
        return ForumMessage::query()
            ->where('group_id', $group->id)
            ->where('sender_id', $user->id)
            ->whereNotNull('scheduled_for')
            ->whereNull('dispatched_at')
            ->whereNull('cancelled_at')
            ->with(['sender.companyUser.media', 'media', 'poll.options', 'poll.votes'])
            ->orderBy('scheduled_for')
            ->get();
    }

    private function presentable(ForumMessage $message): ForumMessage
    {
        return $message->load(['sender.companyUser.media', 'media', 'group:id,forum_id,allow_reactions', 'replyTo.sender.companyUser.media', 'reactions', 'poll.options', 'poll.votes']);
    }

    private function publish(ForumGroup $group, ForumMessage $message, User $sender): void
    {
        event(new ForumMessageCreated($group->id, ForumPresenter::message($message), (string) $group->forum_id));

        $senderId = (string) $sender->id;
        $recipientIds = ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->reject(fn (string $id) => $id === '' || $id === $senderId)
            ->unique()
            ->values()
            ->all();

        if ($recipientIds === []) {
            Log::warning('Forum message push skipped: no other members in the group', [
                'group_id' => (string) $group->id,
                'sender_id' => $senderId,
            ]);

            return;
        }

        $lastMessage = ForumPresenter::lastMessage($message) ?? [];
        $snapshot = $this->groups->unreadSnapshot((string) $group->id, (string) ($group->forum_id ?? ''), $recipientIds);

        foreach ($recipientIds as $recipientId) {
            $counts = $snapshot[$recipientId] ?? ['group' => 1, 'forum' => 1];
            event(new ForumGroupActivity(
                [$recipientId],
                (string) $group->id,
                $lastMessage,
                (string) $group->forum_id,
                $group->name,
                $counts['group'],
                $counts['forum'],
            ));
        }

        $this->push->notifyMessage($group, $message, $recipientIds);
    }
}
