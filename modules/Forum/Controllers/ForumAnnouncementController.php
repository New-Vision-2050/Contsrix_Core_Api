<?php

declare(strict_types=1);

namespace Modules\Forum\Controllers;

use App\Http\Controllers\Controller;
use BasePackage\Shared\Presenters\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumAnnouncement;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\Forum\Models\ForumAnnouncementReply;
use Modules\Forum\Requests\EmailForumAnnouncementsRequest;
use Modules\Forum\Requests\PublishForumAnnouncementRequest;
use Modules\Forum\Requests\ReactToForumMessageRequest;
use Modules\Forum\Services\ForumAccessService;
use Modules\Forum\Services\ForumAnnouncementService;
use Modules\User\Models\User;

class ForumAnnouncementController extends Controller
{
    public function __construct(
        private ForumAccessService $access,
        private ForumAnnouncementService $announcements,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $forum = $this->forum($request, false);
        $publishIds = $this->access->publishingForumIds($request->user());
        $canPublish = $forum !== null
            ? in_array((string) $forum->id, $publishIds, true)
            : $publishIds !== [];
        $requested = $request->query('status');
        $status = $canPublish
            ? (is_string($requested) && $requested !== '' ? $requested : null)
            : 'published';

        $result = $this->announcements->paginate(
            $request->user(),
            max(1, (int) $request->query('page', 1)),
            max(1, min((int) $request->query('per_page', 15), 100)),
            $forum?->id,
            $status,
            $request->query('search'),
            $publishIds,
        );

        $extra = [
            'unread_count' => $this->announcements->unreadCount($request->user(), $forum?->id),
            'can_create' => $canPublish,
            'can_publish_announcements' => $canPublish,
            'can_delete_announcements' => $canPublish,
        ];
        if ($forum !== null) {
            $extra['stats'] = $this->announcements->stats((string) $forum->id);
        }

        return Json::items(
            $result['items']->all(),
            $extra,
            paginationSettings: $result['pagination'],
        );
    }

    public function store(PublishForumAnnouncementRequest $request): JsonResponse
    {
        $forum = $this->forum($request, true) ?? $this->publishingForum($request);

        $scheduled = $request->filled('scheduled_for')
            ? \Illuminate\Support\Carbon::parse($request->validated('scheduled_for'))
            : null;

        $announcement = $this->announcements->publish(
            $request->user(),
            $request->validated('title'),
            $request->validated('body'),
            $request->file('attachments', []) ?? [],
            $forum->id,
            $request->validated()['status'] ?? 'published',
            $request->boolean('notify', true),
            $request->boolean('requires_ack'),
            $request->boolean('ack_all'),
            $request->validated('ack_user_ids') ?? [],
            $scheduled,
        );
        $announcement = $this->announcements->withAckState($announcement, $request->user());

        return Json::created(ForumPresenter::announcement($announcement, false));
    }

    public function update(PublishForumAnnouncementRequest $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $announcement = $this->announcements->find($id, $this->forum($request, false)?->id);
        $this->access->assertCanPublish($request->user(), $this->announcementForum($announcement));

        $announcement = $this->announcements->update(
            $announcement,
            $request->user(),
            $request->safe()->only(['title', 'body', 'status', 'notify']),
            $request->file('attachments', []) ?? [],
        );

        return Json::item(ForumPresenter::announcement($announcement, false));
    }

    public function replies(Request $request, string $id): JsonResponse
    {
        $announcement = $this->openAnnouncement($request, $id);

        return Json::items($this->announcements->replies($announcement));
    }

    public function reply(Request $request, string $id): JsonResponse
    {
        $announcement = $this->openAnnouncement($request, $id);
        $body = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ])['body'];

        return Json::created($this->announcements->reply($announcement, $request->user(), $body));
    }

    public function deleteReply(Request $request, string $id, string $replyId): JsonResponse
    {
        $announcement = $this->openAnnouncement($request, $id);
        $replyId = $request->route('replyId') ?: $replyId;
        $reply = ForumAnnouncementReply::query()
            ->where('announcement_id', $announcement->id)
            ->findOrFail($replyId);
        $this->announcements->deleteReply($announcement, $reply, $request->user());

        return Json::deleted();
    }

    public function react(ReactToForumMessageRequest $request, string $id): JsonResponse
    {
        $announcement = $this->openAnnouncement($request, $id);
        $announcement = $this->announcements->toggleReaction(
            $announcement,
            $request->user(),
            $request->validated('emoji'),
        );

        return Json::item(ForumPresenter::announcement($announcement, null));
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $announcement = $this->announcements->find($id, $this->forum($request, false)?->id);
        $announcement = $this->announcements->acknowledge($announcement, $request->user());

        return Json::item(ForumPresenter::announcement($announcement, true));
    }

    public function acks(Request $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $announcement = $this->announcements->find($id, $this->forum($request, false)?->id);

        return Json::item($this->announcements->acks($announcement, $request->user()));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $announcement = $this->announcements->find($id, $this->forum($request, false)?->id);
        $announcement = $this->announcements->cancelSchedule($announcement, $request->user());

        return Json::item(ForumPresenter::announcement($announcement, false));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $announcement = $this->announcements->find($id, $this->forum($request, false)?->id);
        $this->access->assertCanPublish($request->user(), $this->announcementForum($announcement));

        $this->announcements->delete($announcement, $request->user());

        return Json::deleted();
    }

    public function email(EmailForumAnnouncementsRequest $request): JsonResponse
    {
        $forum = $this->forum($request, false);
        abort_if($forum === null, 404);

        return Json::item($this->announcements->email(
            $forum,
            $request->user(),
            $request->validated('subject'),
            $request->validated('body'),
            $request->announcementIds(),
            $request->toIds(),
            $request->toAll(),
            $request->mentionIds(),
        ));
    }

    public function mentions(Request $request): JsonResponse
    {
        $forum = $this->forum($request, false);
        abort_if($forum === null, 404);

        $ids = $forum->members()->pluck('user_id')
            ->merge($forum->admins()->pluck('user_id'))
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        $users = User::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name']);

        return Json::items($users->map(fn (User $user) => [
            'id' => (string) $user->id,
            'name' => $user->name,
        ])->filter(fn (array $row) => is_string($row['name']) && $row['name'] !== '')->values()->all());
    }

    public function readers(Request $request, string $id): JsonResponse
    {
        $id = $this->resourceId($request, $id);
        $forum = $this->forum($request, false);
        $announcement = $this->announcements->find($id, $forum?->id);
        if ($forum !== null) {
            $this->access->assertCanOpen($request->user(), $forum);
        }

        return Json::item($this->announcements->readers($announcement, $request->user()));
    }

    public function markRead(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['sometimes', 'array'],
            'ids.*' => ['string'],
        ])['ids'] ?? null;

        $forum = $this->forum($request, false);
        $this->announcements->markRead($request->user(), $ids, $forum?->id);

        return Json::item(['unread_count' => $this->announcements->unreadCount($request->user(), $forum?->id)]);
    }

    private function openAnnouncement(Request $request, string $id): ForumAnnouncement
    {
        $id = $this->resourceId($request, $id);
        $forum = $this->forum($request, false);
        abort_if($forum === null, 404);

        return $this->announcements->find($id, (string) $forum->id);
    }

    private function resourceId(Request $request, string $injected): string
    {
        $routed = $request->route('id');

        return is_string($routed) && $routed !== '' ? $routed : $injected;
    }

    private function forum(Request $request, bool $managersOnly): ?Forum
    {
        $id = $request->route('forumId');
        if (! is_string($id) || $id === '') {
            return null;
        }

        $forum = Forum::query()->findOrFail($id);
        if ($managersOnly) {
            $this->access->assertCanPublish($request->user(), $forum);
        } else {
            $this->access->assertCanOpen($request->user(), $forum);
        }

        return $forum;
    }

    private function announcementForum(ForumAnnouncement $announcement): Forum
    {
        return Forum::query()->findOrFail($announcement->forum_id);
    }

    private function publishingForum(Request $request): Forum
    {
        $ids = $this->access->publishingForumIds($request->user());
        abort_if($ids === [], 403, __('forum::forum.announcements_forbidden'));

        $forum = Forum::query()->whereIn('id', $ids)->orderBy('created_at')->first();
        abort_if($forum === null, 403, __('forum::forum.announcements_forbidden'));

        return $forum;
    }
}
