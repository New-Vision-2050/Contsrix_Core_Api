<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Forum\Enums\ForumMessageType;
use Modules\Forum\Events\ForumGroupActivity;
use Modules\Forum\Mail\ForumMessageMail;
use Modules\Forum\Events\ForumMessageCreated;
use Modules\Forum\Events\ForumMessageDeleted;
use Modules\Forum\Events\ForumMessageUpdated;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMessage;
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
            ->with(['sender', 'media', 'group:id,forum_id', 'replyTo.sender'])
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
    ): ForumMessage {
        $member = $this->access->membership($group, $user);

        abort_unless($this->access->canSend($group, $user, $member), 403, __('forum::forum.cannot_send'));
        abort_unless(
            in_array($type->value, $this->access->allowedTypes($group, $user, $member), true),
            403,
            __('forum::forum.type_not_allowed'),
        );

        $reply = $this->replyTarget($group, $replyToId);

        $message = ForumMessage::query()->create([
            'group_id' => $group->id,
            'sender_id' => $user->id,
            'reply_to_id' => $reply?->id,
            'type' => $type->value,
            'body' => $body,
            'mentions' => $this->mentionPayload($group, $mentionIds),
            'duration_seconds' => $type === ForumMessageType::VOICE ? $durationSeconds : null,
        ]);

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
        $message->load('media');

        if ($member !== null) {
            $member->update(['last_read_at' => now()]);
        }

        $this->publish($group, $message, $user);

        return $message;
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
        $actorEmail = strtolower(trim((string) $actor->email));
        $senderIds = $messages->pluck('sender_id')->map(fn ($id) => strtolower((string) $id))->all();
        $mentionIds = array_map(fn ($id) => strtolower((string) $id), $mentionIds);
        $emails = $this->emailsByUserId($group, array_merge($senderIds, $mentionIds));

        $to = [];
        foreach ($senderIds as $senderId) {
            if ($senderId === '' || $senderId === $actorId) {
                continue;
            }
            $email = $emails[$senderId] ?? null;
            if ($email === null || strtolower($email) === $actorEmail) {
                continue;
            }
            $to[strtolower($email)] = $email;
        }

        $cc = [];
        foreach ($mentionIds as $mentionId) {
            $email = $emails[(string) $mentionId] ?? null;
            if ($email === null || strtolower($email) === $actorEmail) {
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

    private function presentable(ForumMessage $message): ForumMessage
    {
        return $message->load(['sender', 'media', 'group:id,forum_id', 'replyTo.sender']);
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
