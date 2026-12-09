<?php

declare(strict_types=1);

namespace Modules\Forum\Controllers;

use App\Http\Controllers\Controller;
use BasePackage\Shared\Presenters\Json;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Forum\Models\Forum;
use Modules\Forum\Models\ForumMessage;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\Forum\Requests\EmailForumMessagesRequest;
use Modules\Forum\Requests\ReactToForumMessageRequest;
use Modules\Forum\Requests\FileForumReportRequest;
use Modules\Forum\Requests\SendForumMessageRequest;
use Modules\Forum\Requests\UpdateForumMessageRequest;
use Modules\Forum\Services\ForumAccessService;
use Modules\Forum\Services\ForumGroupService;
use Modules\Forum\Services\ForumMessageService;
use Modules\Forum\Services\ForumReportService;

class ForumMessageController extends Controller
{
    public function __construct(
        private ForumAccessService $access,
        private ForumGroupService $groups,
        private ForumMessageService $messages,
        private ForumReportService $reports,
    ) {}

    public function index(Request $request, string $groupId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $this->groups->markRead($group, $request->user());

        $limit = max(1, min((int) $request->query('limit', 30), 100));
        $result = $this->messages->list($group, $request->query('before_id'), $limit);

        $viewerId = strtolower((string) $request->user()->id);
        $forumAdmin = $this->access->isForumManager($request->user(), (string) ($group->forum_id ?? ''));
        $groupAdmin = $this->access->membership($group, $request->user())?->role === \Modules\Forum\Enums\ForumMemberRole::ADMIN;

        return Json::items(
            $result['messages']->map(function (ForumMessage $m) use ($viewerId, $forumAdmin, $groupAdmin) {
                $row = ForumPresenter::message($m);
                $row['can_see_readers'] = $forumAdmin || $groupAdmin || strtolower((string) $m->sender_id) === $viewerId;

                return $row;
            })->all(),
            ['has_more' => $result['has_more']],
        );
    }

    public function store(SendForumMessageRequest $request, string $groupId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $group = $this->groups->find($groupId, $this->forumId($request));

        $message = $this->messages->send(
            $group,
            $request->user(),
            $request->messageType(),
            $request->validated('body'),
            $request->attachments(),
            $request->durationSeconds(),
            $request->validated('reply_to_id'),
            $request->mentionIds(),
        );

        return Json::created(ForumPresenter::message($message));
    }

    public function email(EmailForumMessagesRequest $request, string $groupId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());

        return Json::item($this->messages->email(
            $group,
            $request->user(),
            $request->validated('subject'),
            $request->validated('body'),
            $request->messageIds(),
            $request->mentionIds(),
        ));
    }

    public function update(UpdateForumMessageRequest $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());

        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($messageId);
        $message->setRelation('group', $group);
        $message = $this->messages->edit($message, $request->user(), $request->validated('body'), $request->mentionIds());

        return Json::item(ForumPresenter::message($message));
    }

    public function destroy(Request $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());

        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($messageId);
        $message->setRelation('group', $group);
        $message = $this->messages->delete($message, $request->user());

        return Json::item(ForumPresenter::message($message));
    }

    public function forward(Request $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $targetId = $request->validate([
            'target_group_id' => ['required', 'uuid'],
        ])['target_group_id'];

        $source = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($source, $request->user());
        $message = ForumMessage::query()->where('group_id', $source->id)->findOrFail($messageId);
        $target = $this->groups->find($targetId);

        $copy = $this->messages->forward($source, $message, $target, $request->user());

        return Json::created(ForumPresenter::message($copy));
    }

    public function readers(Request $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($messageId);

        return Json::item($this->messages->readers($group, $message, $request->user()));
    }

    public function react(ReactToForumMessageRequest $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $group = $this->groups->find($groupId, $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($messageId);

        $message = $this->messages->toggleReaction($group, $message, $request->user(), $request->validated('emoji'));

        return Json::item(ForumPresenter::message($message));
    }

    public function report(FileForumReportRequest $request, string $groupId, string $messageId): JsonResponse
    {
        $groupId = $this->groupId($request, $groupId);
        $messageId = $this->messageId($request, $messageId);
        $forumId = $this->forumId($request);
        $group = $this->groups->find($groupId, $forumId);
        $this->access->assertCanView($group, $request->user());
        $forum = Forum::query()->findOrFail($group->forum_id);
        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($messageId);

        $report = $this->reports->file($forum, $group, $message, $request->user(), $request->validated('reason'));

        return Json::created(['id' => $report->id, 'status' => $report->status->value]);
    }

    private function forumId(Request $request): ?string
    {
        $id = $request->route('forumId');

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * On `/forums/{forumId}/groups/{groupId}/...` the injected argument is the
     * forum id. Read the group id from the route parameter named `groupId`.
     */
    private function groupId(Request $request, string $injected): string
    {
        $routed = $request->route('groupId');

        return is_string($routed) && $routed !== '' ? $routed : $injected;
    }

    private function messageId(Request $request, string $injected): string
    {
        $routed = $request->route('messageId');

        return is_string($routed) && $routed !== '' ? $routed : $injected;
    }
}
