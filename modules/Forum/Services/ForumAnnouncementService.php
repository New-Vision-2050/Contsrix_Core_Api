<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\Forum\Events\ForumAnnouncementPublished;
use Modules\Forum\Mail\ForumMessageMail;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumAnnouncement;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\Shared\Media\Services\FileUploadService;
use Modules\User\Models\User;

class ForumAnnouncementService
{
    public function __construct(
        private ForumPushNotificationService $push,
        private ForumLocator $forums,
        private ForumActivityLogger $activity,
        private ForumAudience $audience,
        private FileUploadService $fileUploadService,
    ) {}

    public function query(?string $forumId = null, ?string $status = null): Builder
    {
        return ForumAnnouncement::query()
            ->where('company_id', tenant('id'))
            ->when($forumId, fn (Builder $q) => $q->where('forum_id', $forumId))
            ->when($status, fn (Builder $q) => $q->where('status', $status));
    }

    /**
     * People who opened this announcement, excluding its author.
     *
     * @return array{seen_count: int, readers: array<int, array{id: string, name: string|null, seen_at: string|null}>}
     */
    public function readers(ForumAnnouncement $announcement, User $viewer): array
    {
        $isAuthor = strtolower((string) $announcement->created_by) === strtolower((string) $viewer->id);
        $isForumAdmin = app(ForumAccessService::class)->isForumManager($viewer, (string) $announcement->forum_id);
        abort_unless($isAuthor || $isForumAdmin, 403, __('forum::forum.readers_forbidden'));

        $reads = DB::table('forum_announcement_reads')
            ->where('announcement_id', $announcement->id)
            ->where('user_id', '!=', $announcement->created_by)
            ->orderBy('read_at')
            ->get(['user_id', 'read_at']);

        $users = User::query()
            ->whereIn('id', $reads->pluck('user_id'))
            ->get(['id', 'name'])
            ->keyBy(fn (User $user) => strtolower((string) $user->id));

        $readers = $reads->map(function ($read) use ($users) {
            $id = strtolower((string) $read->user_id);
            $user = $users->get($id);

            return [
                'id' => (string) $read->user_id,
                'name' => $user?->name,
                'seen_at' => $read->read_at ? \Illuminate\Support\Carbon::parse($read->read_at)->toISOString() : null,
            ];
        })->values()->all();

        return ['seen_count' => count($readers), 'readers' => $readers];
    }

    public function find(string $id, ?string $forumId = null): ForumAnnouncement
    {
        return $this->query($forumId)->findOrFail($id);
    }

    /**
     * Same recipients as a group email: authors of the selected announcements are To,
     * mentions are CC. Every selected announcement must belong to the actor.
     *
     * @param array<int, string> $announcementIds
     * @param array<int, string> $toIds
     * @param array<int, string> $mentionIds
     * @return array{subject: string, to: array<int, string>, cc: array<int, string>, announcement_ids: array<int, string>}
     */
    public function email(Forum $forum, User $actor, string $subject, string $body, array $announcementIds, array $toIds, bool $toAll, array $mentionIds): array
    {
        $announcements = $this->query((string) $forum->id)
            ->whereIn('id', $announcementIds)
            ->with(['author', 'media'])
            ->orderBy('created_at')
            ->get();

        if ($announcements->count() !== count(array_unique($announcementIds))) {
            throw ValidationException::withMessages([
                'announcement_ids' => [__('forum::forum.email_announcements_missing')],
            ]);
        }

        $actorId = strtolower((string) $actor->id);
        foreach ($announcements as $announcement) {
            abort_unless(
                strtolower((string) $announcement->created_by) === $actorId,
                403,
                __('forum::forum.email_announcement_owner'),
            );
        }

        $actorEmail = trim((string) $actor->email);
        $mentionIds = array_map(fn ($id) => strtolower((string) $id), $mentionIds);
        if ($toAll) {
            $toIds = $forum->members()->pluck('user_id')
                ->merge($forum->admins()->pluck('user_id'))
                ->map(fn ($id) => strtolower((string) $id))
                ->unique()
                ->reject(fn (string $id) => $id === $actorId)
                ->values()
                ->all();
        } else {
            $toIds = array_map(fn ($id) => strtolower((string) $id), $toIds);
        }

        $emails = $this->emailsFor(array_merge($toIds, $mentionIds));
        if ($actorId !== '' && $actorEmail !== '') {
            $emails[$actorId] = $emails[$actorId] ?? $actorEmail;
        }

        $to = [];
        foreach ($toIds as $toId) {
            $email = $emails[$toId] ?? null;
            if ($email === null) {
                continue;
            }
            $to[strtolower($email)] = $email;
        }

        $cc = [];
        foreach ($mentionIds as $mentionId) {
            $email = $emails[$mentionId] ?? null;
            if ($email === null) {
                continue;
            }
            $key = strtolower($email);
            if (isset($to[$key]) || isset($cc[$key])) {
                continue;
            }
            $cc[$key] = $email;
        }

        if ($to === []) {
            throw ValidationException::withMessages([
                'to' => [__('forum::forum.email_recipient_missing')],
            ]);
        }

        $quotes = $announcements->map(function (ForumAnnouncement $announcement) {
            $files = $announcement->getMedia(ForumAnnouncement::ATTACHMENT_COLLECTION)
                ->map(fn ($media) => $media->getFullUrl())
                ->filter(fn ($url) => is_string($url) && $url !== '')
                ->values()
                ->all();

            return [
                'sender' => (string) ($announcement->author?->name ?? ''),
                'at' => $announcement->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?? '',
                'text' => trim((string) $announcement->title . "\n" . (string) $announcement->body),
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
                $actorEmail !== '' ? $actorEmail : null,
                $forum->name,
                $quotes,
            ));
        } catch (\Throwable $exception) {
            Log::error('Forum announcement email failed', [
                'forum_id' => (string) $forum->id,
                'error' => $exception->getMessage(),
            ]);
            abort(502, __('forum::forum.email_failed'));
        }

        return [
            'subject' => $subject,
            'to' => array_values($to),
            'cc' => array_values($cc),
            'announcement_ids' => $announcements->pluck('id')->map(fn ($id) => (string) $id)->all(),
        ];
    }

    /**
     * @param array<int, string> $ids
     * @return array<string, string>
     */
    private function emailsFor(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn ($id) => strtolower(trim((string) $id)),
            $ids,
        ), fn ($id) => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $emails = [];
        $users = User::query()->whereIn('id', $ids)->with('companyUser')->get();
        foreach ($users as $user) {
            $email = trim((string) ($user->email ?? ''));
            if ($email === '') {
                $email = trim((string) ($user->companyUser?->email ?? ''));
            }
            if ($email === '' && $user->global_company_user_id) {
                $email = trim((string) (CompanyUser::query()
                    ->withoutParentModel()
                    ->where('global_id', $user->global_company_user_id)
                    ->value('email') ?? ''));
            }
            if ($email !== '') {
                $emails[strtolower((string) $user->id)] = $email;
            }
        }

        return $emails;
    }

    /**
     * @return array{items: \Illuminate\Support\Collection<int, array<string, mixed>>, pagination: array<string, int>}
     */
    /**
     * @param array<int, string> $manageForumIds Forums whose announcements this user may edit or delete
     */
    public function paginate(User $user, int $page, int $perPage, ?string $forumId = null, ?string $status = null, ?string $search = null, array $manageForumIds = []): array
    {
        $paginator = $this->query($forumId, $status)
            ->with(['author', 'media'])
            ->when($search, fn (Builder $q) => $q->where(function (Builder $q) use ($search) {
                $q->where('title', 'like', '%' . $search . '%')->orWhere('body', 'like', '%' . $search . '%');
            }))
            ->latest()
            ->paginate($perPage, ['*'], 'page', $page);

        $readIds = DB::table('forum_announcement_reads')
            ->where('user_id', $user->id)
            ->whereIn('announcement_id', $paginator->pluck('id'))
            ->pluck('announcement_id')
            ->all();

        return [
            'items' => $paginator->getCollection()->map(function (ForumAnnouncement $a) use ($user, $readIds, $manageForumIds) {
                $row = ForumPresenter::announcement(
                    $a,
                    in_array($a->id, $readIds, true) || (string) $a->created_by === (string) $user->id,
                    in_array((string) $a->forum_id, $manageForumIds, true),
                );
                $row['can_see_readers'] = strtolower((string) $a->created_by) === strtolower((string) $user->id)
                    || app(ForumAccessService::class)->isForumManager($user, (string) $a->forum_id);

                return $row;
            }),
            'pagination' => self::pagination($paginator),
        ];
    }

    public function unreadCount(User $user, ?string $forumId = null): int
    {
        return $this->query($forumId, 'published')
            ->where(function (Builder $q) use ($user) {
                $q->whereNull('created_by')->orWhere('created_by', '!=', $user->id);
            })
            ->whereNotExists(function ($q) use ($user) {
                $q->select(DB::raw(1))
                    ->from('forum_announcement_reads as r')
                    ->whereColumn('r.announcement_id', 'forum_announcements.id')
                    ->where('r.user_id', $user->id);
            })
            ->count();
    }

    /**
     * @param array<int, UploadedFile> $attachments
     */
    public function publish(
        User $author,
        ?string $title,
        string $body,
        array $attachments = [],
        ?string $forumId = null,
        string $status = 'published',
        bool $notify = true,
    ): ForumAnnouncement {
        $forumId ??= $this->forums->defaultForum()->id;

        $announcement = ForumAnnouncement::query()->create([
            'forum_id' => $forumId,
            'title' => $title,
            'body' => $body,
            'status' => $status,
            'notify' => $notify,
            'created_by' => $author->id,
        ]);

        if ($attachments !== []) {
            $this->fileUploadService->uploadFile(
                model: $announcement,
                file: $attachments,
                filePath: 'forum/announcements',
                collectionName: ForumAnnouncement::ATTACHMENT_COLLECTION,
                visibility: 'private',
            );
        }

        $announcement->setRelation('author', $author);
        $announcement->load('media');
        $this->afterSave($announcement, $author);

        return $announcement;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, UploadedFile> $attachments
     */
    public function update(ForumAnnouncement $announcement, User $author, array $data, array $attachments = []): ForumAnnouncement
    {
        $announcement->update($data);

        if ($attachments !== []) {
            $this->fileUploadService->uploadFile(
                model: $announcement,
                file: $attachments,
                filePath: 'forum/announcements',
                collectionName: ForumAnnouncement::ATTACHMENT_COLLECTION,
                visibility: 'private',
            );
        }

        $announcement->load(['author', 'media']);
        $this->afterSave($announcement, $author);

        return $announcement;
    }

    private function afterSave(ForumAnnouncement $announcement, User $author): void
    {
        if ($announcement->status !== 'published') {
            return;
        }

        DB::table('forum_announcement_reads')->insertOrIgnore([
            'announcement_id' => $announcement->id,
            'user_id' => $author->id,
            'read_at' => now(),
        ]);

        $forum = Forum::query()->find($announcement->forum_id);
        $payload = ForumPresenter::announcement($announcement, true);

        event(new ForumAnnouncementPublished(
            (string) $announcement->company_id,
            $payload,
            (string) $announcement->forum_id,
        ));

        $this->activity->log(
            (string) $announcement->forum_id,
            $author,
            'announcement.published',
            'announcement',
            (string) $announcement->id,
            $announcement->title,
        );

        if ($announcement->notify && $forum !== null) {
            $this->push->notifyAnnouncement(
                $announcement,
                $this->audience->ids($forum, (string) $author->id),
            );
        }
    }

    public function delete(ForumAnnouncement $announcement, ?User $actor = null): void
    {
        $this->activity->log(
            (string) $announcement->forum_id,
            $actor,
            'announcement.deleted',
            'announcement',
            (string) $announcement->id,
            $announcement->title,
        );
        $announcement->clearMediaCollection(ForumAnnouncement::ATTACHMENT_COLLECTION);
        $announcement->delete();
    }

    /**
     * @param array<int, string>|null $ids null marks every announcement as read
     */
    public function markRead(User $user, ?array $ids = null, ?string $forumId = null): void
    {
        $query = $this->query($forumId, 'published');
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }

        $rows = $query->pluck('id')->map(fn ($id) => [
            'announcement_id' => $id,
            'user_id' => $user->id,
            'read_at' => now(),
        ])->all();

        if ($rows !== []) {
            DB::table('forum_announcement_reads')->insertOrIgnore($rows);
        }
    }

    /**
     * @return array{total: int, published: int, drafts: int}
     */
    public function stats(?string $forumId): array
    {
        $base = $this->query($forumId);

        return [
            'total' => (clone $base)->count(),
            'published' => (clone $base)->where('status', 'published')->count(),
            'drafts' => (clone $base)->where('status', 'draft')->count(),
        ];
    }

    /**
     * @param \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, mixed> $paginator
     * @return array{page: int, next_page: int|null, last_page: int, result_count: int}
     */
    public static function pagination($paginator): array
    {
        return [
            'page' => $paginator->currentPage(),
            'next_page' => $paginator->currentPage() < $paginator->lastPage() ? $paginator->currentPage() + 1 : null,
            'last_page' => $paginator->lastPage(),
            'result_count' => $paginator->total(),
        ];
    }
}
