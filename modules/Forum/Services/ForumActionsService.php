<?php

declare(strict_types=1);

namespace Modules\Forum\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Forum\Models\ForumAnnouncement;
use Modules\Forum\Models\ForumGroup;
use Modules\Forum\Models\ForumGroupMember;
use Modules\Forum\Models\ForumMessage;
use Modules\Forum\Models\ForumMessageReminder;
use Modules\Forum\Models\ForumTask;
use Modules\Forum\Presenters\ForumPresenter;
use Modules\User\Models\User;
use Mpdf\Mpdf;

class ForumActionsService
{
    public function __construct(
        private ForumMessageService $messages,
        private ForumAnnouncementService $announcements,
        private ForumPushNotificationService $push,
    ) {}

    /**
     * @param array<int, string> $messageIds
     * @return array<string, mixed>
     */
    public function createTask(ForumGroup $group, User $actor, string $title, ?string $body, string $assigneeId, array $messageIds, ?string $dueAt): array
    {
        $this->assertMember($group, $assigneeId);
        $messages = $this->selectedMessages($group, $messageIds);

        $task = ForumTask::query()->create([
            'group_id' => $group->id,
            'created_by' => $actor->id,
            'assignee_id' => $assigneeId,
            'title' => $title,
            'body' => $body,
            'message_ids' => $messages->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
            'due_at' => $dueAt !== null && $dueAt !== '' ? Carbon::parse($dueAt) : null,
            'status' => 'open',
        ]);
        $task->setRelation('author', $actor);
        $task->load('assignee');

        if ((string) $assigneeId !== (string) $actor->id) {
            $this->push->notifyUsers(
                [$assigneeId],
                $group->name,
                $title,
                [
                    'type' => 'forum_task',
                    'forum_id' => (string) ($group->forum_id ?? ''),
                    'group_id' => (string) $group->id,
                    'task_id' => (string) $task->id,
                ],
                (string) ($group->company_id ?? ''),
            );
        }

        return $this->taskPayload($task);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tasks(ForumGroup $group): array
    {
        return ForumTask::query()
            ->where('group_id', $group->id)
            ->with(['assignee', 'author'])
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (ForumTask $task) => $this->taskPayload($task))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function completeTask(ForumGroup $group, ForumTask $task, User $user): array
    {
        abort_unless((string) $task->group_id === (string) $group->id, 404);
        $allowed = (string) $task->assignee_id === (string) $user->id
            || (string) $task->created_by === (string) $user->id;
        abort_unless($allowed, 403, __('forum::forum.only_admins'));

        if ($task->status !== 'done') {
            $task->update(['status' => 'done', 'completed_at' => now()]);
        }

        return $this->taskPayload($task->load(['assignee', 'author']));
    }

    /**
     * @return array<string, mixed>
     */
    public function remind(ForumGroup $group, ForumMessage $message, User $actor, string $userId, string $remindAt): array
    {
        abort_if($message->deleted_at !== null, 422, __('forum::forum.cannot_edit'));
        $this->assertMember($group, $userId);
        $when = Carbon::parse($remindAt);
        abort_unless($when->isFuture(), 422, __('forum::forum.schedule_future'));

        $reminder = ForumMessageReminder::query()->create([
            'group_id' => $group->id,
            'message_id' => $message->id,
            'created_by' => $actor->id,
            'user_id' => $userId,
            'remind_at' => $when,
        ]);

        return $this->reminderPayload($reminder);
    }

    public function cancelReminder(ForumMessageReminder $reminder, User $user): void
    {
        abort_unless((string) $reminder->created_by === (string) $user->id, 403, __('forum::forum.cannot_edit'));
        abort_if($reminder->sent_at !== null, 422, __('forum::forum.schedule_closed'));
        $reminder->update(['cancelled_at' => now()]);
    }

    /**
     * @param array<int, string> $messageIds
     * @param array<int, string> $mentionIds
     * @return array<string, mixed>|string
     */
    public function minutes(ForumGroup $group, User $actor, string $subject, string $body, array $messageIds, array $mentionIds, string $delivery): array|string
    {
        if ($delivery === 'download') {
            $messages = $this->selectedMessages($group, $messageIds);

            return $this->pdf($group, $actor, $subject, $body, $messages);
        }

        return $this->messages->email($group, $actor, $subject, $body, $messageIds, $mentionIds);
    }

    public function dispatchDue(): void
    {
        ForumMessage::query()
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', now())
            ->whereNull('dispatched_at')
            ->whereNull('cancelled_at')
            ->orderBy('scheduled_for')
            ->limit(50)
            ->get()
            ->each(fn (ForumMessage $message) => $this->messages->release($message));

        ForumAnnouncement::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', now())
            ->whereNull('dispatched_at')
            ->whereNull('cancelled_at')
            ->orderBy('scheduled_for')
            ->limit(50)
            ->get()
            ->each(fn (ForumAnnouncement $announcement) => $this->announcements->release($announcement));

        ForumMessageReminder::query()
            ->where('remind_at', '<=', now())
            ->whereNull('sent_at')
            ->whereNull('cancelled_at')
            ->with(['message.sender', 'message.group'])
            ->orderBy('remind_at')
            ->limit(50)
            ->get()
            ->each(function (ForumMessageReminder $reminder) {
                $updated = ForumMessageReminder::query()
                    ->whereKey($reminder->id)
                    ->whereNull('sent_at')
                    ->whereNull('cancelled_at')
                    ->update(['sent_at' => now()]);
                if ($updated === 0 || $reminder->message === null) {
                    return;
                }

                $group = $reminder->message->group;
                $this->push->notifyUsers(
                    [(string) $reminder->user_id],
                    $group?->name ?: __('forum::forum.default_name'),
                    ForumPresenter::preview($reminder->message),
                    [
                        'type' => 'forum_reminder',
                        'forum_id' => (string) ($group?->forum_id ?? ''),
                        'group_id' => (string) $reminder->group_id,
                        'message_id' => (string) $reminder->message_id,
                    ],
                    (string) ($reminder->company_id ?? $group?->company_id ?? ''),
                );
            });
    }

    /**
     * @param array<int, string> $messageIds
     */
    private function selectedMessages(ForumGroup $group, array $messageIds): \Illuminate\Support\Collection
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

        return $messages;
    }

    private function assertMember(ForumGroup $group, string $userId): void
    {
        $exists = ForumGroupMember::query()
            ->where('group_id', $group->id)
            ->where('user_id', $userId)
            ->exists();
        abort_unless($exists, 422, __('forum::forum.not_member'));
    }

    /**
     * @return array<string, mixed>
     */
    private function taskPayload(ForumTask $task): array
    {
        return [
            'id' => $task->id,
            'group_id' => $task->group_id,
            'title' => $task->title,
            'body' => $task->body,
            'message_ids' => array_values($task->message_ids ?? []),
            'due_at' => $task->due_at?->toISOString(),
            'status' => $task->status,
            'completed_at' => $task->completed_at?->toISOString(),
            'assignee' => ForumPresenter::user($task->assignee),
            'author' => ForumPresenter::user($task->author),
            'created_at' => $task->created_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reminderPayload(ForumMessageReminder $reminder): array
    {
        return [
            'id' => $reminder->id,
            'group_id' => $reminder->group_id,
            'message_id' => $reminder->message_id,
            'user_id' => $reminder->user_id,
            'remind_at' => $reminder->remind_at?->toISOString(),
            'sent_at' => $reminder->sent_at?->toISOString(),
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, ForumMessage> $messages
     */
    private function pdf(ForumGroup $group, User $actor, string $subject, string $body, $messages): string
    {
        $blocks = '';
        foreach ($messages as $message) {
            $blocks .= '<div style="margin:0 0 12px;padding:12px;border:1px solid #ddd;border-radius:8px;">'
                . '<div style="font-weight:700;">' . e($message->sender?->name ?? '') . '</div>'
                . '<div style="font-size:12px;color:#666;">' . e($message->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?? '') . '</div>'
                . '<div style="margin-top:8px;white-space:pre-wrap;">' . e(ForumPresenter::preview($message)) . '</div>'
                . '</div>';
        }

        $html = '<html dir="rtl"><body style="font-family:dejavusans,sans-serif;">'
            . '<h1>' . e($subject) . '</h1>'
            . '<p style="white-space:pre-wrap;">' . e($body) . '</p>'
            . '<p style="color:#666;">' . e($group->name) . ' — ' . e((string) $actor->name) . '</p>'
            . $blocks
            . '</body></html>';

        try {
            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'default_font' => 'dejavusans',
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
            ]);
            $pdf->WriteHTML($html);

            return $pdf->Output('', 'S');
        } catch (\Throwable $exception) {
            Log::error('Forum minutes pdf failed', ['error' => $exception->getMessage()]);
            abort(502, __('forum::forum.email_failed'));
        }
    }
}
