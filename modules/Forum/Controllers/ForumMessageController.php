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
use Modules\Forum\Models\ForumMessageReminder;
use Modules\Forum\Models\ForumTask;
use Modules\Forum\Services\ForumAccessService;
use Modules\Forum\Services\ForumActionsService;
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
        private ForumActionsService $actions,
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
            [
                'has_more' => $result['has_more'],
                'pins' => $this->messages->pins($group)->map(fn (ForumMessage $m) => ForumPresenter::message($m))->all(),
            ],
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
            $request->scheduledFor(),
            $request->pollOptions(),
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

    public function pin(Request $request, string $groupId, string $messageId): JsonResponse
    {
        [$group, $message] = $this->messageInGroup($request, $groupId, $messageId);

        return Json::item(ForumPresenter::message($this->messages->pin($group, $message, $request->user())));
    }

    public function unpin(Request $request, string $groupId, string $messageId): JsonResponse
    {
        [$group, $message] = $this->messageInGroup($request, $groupId, $messageId);

        return Json::item(ForumPresenter::message($this->messages->unpin($group, $message, $request->user())));
    }

    public function vote(Request $request, string $groupId, string $messageId): JsonResponse
    {
        [$group, $message] = $this->messageInGroup($request, $groupId, $messageId);
        $optionId = $request->validate(['option_id' => ['required', 'uuid']])['option_id'];

        return Json::item(ForumPresenter::message($this->messages->vote($group, $message, $request->user(), $optionId)));
    }

    public function scheduled(Request $request, string $groupId): JsonResponse
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());

        return Json::items(
            $this->messages->scheduled($group, $request->user())->map(fn (ForumMessage $m) => ForumPresenter::message($m))->all(),
        );
    }

    public function cancelSchedule(Request $request, string $groupId, string $messageId): JsonResponse
    {
        [$group, $message] = $this->messageInGroup($request, $groupId, $messageId);

        return Json::item(ForumPresenter::message($this->messages->cancelSchedule($group, $message, $request->user())));
    }

    public function task(Request $request, string $groupId): JsonResponse
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:5000'],
            'assignee_id' => ['required', 'uuid'],
            'message_ids' => ['required', 'array', 'min:1', 'max:10'],
            'message_ids.*' => ['uuid'],
            'due_at' => ['nullable', 'date'],
        ]);

        return Json::created($this->actions->createTask(
            $group,
            $request->user(),
            $data['title'],
            $data['body'] ?? null,
            $data['assignee_id'],
            $data['message_ids'],
            $data['due_at'] ?? null,
        ));
    }

    public function tasks(Request $request, string $groupId): JsonResponse
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());

        return Json::items($this->actions->tasks($group));
    }

    public function completeTask(Request $request, string $groupId, string $taskId): JsonResponse
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $task = ForumTask::query()->where('group_id', $group->id)->findOrFail($taskId);

        return Json::item($this->actions->completeTask($group, $task, $request->user()));
    }

    public function remind(Request $request, string $groupId, string $messageId): JsonResponse
    {
        [$group, $message] = $this->messageInGroup($request, $groupId, $messageId);
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'remind_at' => ['required', 'date', 'after:now'],
        ]);

        return Json::created($this->actions->remind($group, $message, $request->user(), $data['user_id'], $data['remind_at']));
    }

    public function cancelReminder(Request $request, string $reminderId): JsonResponse
    {
        $reminder = ForumMessageReminder::query()->findOrFail($reminderId);
        $this->actions->cancelReminder($reminder, $request->user());

        return Json::deleted();
    }

    public function minutes(Request $request, string $groupId): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'message_ids' => ['required', 'array', 'min:1', 'max:10'],
            'message_ids.*' => ['uuid'],
            'mentions' => ['sometimes', 'array'],
            'mentions.*' => ['uuid'],
            'delivery' => ['required', 'in:email,download'],
        ]);

        $result = $this->actions->minutes(
            $group,
            $request->user(),
            $data['subject'],
            $data['body'],
            $data['message_ids'],
            $data['mentions'] ?? [],
            $data['delivery'],
        );

        if ($data['delivery'] === 'download') {
            return response($result, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="forum-minutes.pdf"',
            ]);
        }

        return Json::item($result);
    }

    /**
     * @return array{0: \Modules\Forum\Models\ForumGroup, 1: ForumMessage}
     */
    private function messageInGroup(Request $request, string $groupId, string $messageId): array
    {
        $group = $this->groups->find($this->groupId($request, $groupId), $this->forumId($request));
        $this->access->assertCanView($group, $request->user());
        $message = ForumMessage::query()->where('group_id', $group->id)->findOrFail($this->messageId($request, $messageId));
        $message->setRelation('group', $group);

        return [$group, $message];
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
