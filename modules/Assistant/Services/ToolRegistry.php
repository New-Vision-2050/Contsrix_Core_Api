<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Modules\Assistant\Contracts\Tidies;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Asked;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\ToolOutcome;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Models\Action;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Message;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Tools\ChangeRecordTool;
use Modules\Assistant\Tools\GetAttendanceTool;
use Modules\Assistant\Tools\GetLeavesTool;
use Throwable;

/**
 * The one door between the model and our data. The model proposes a call, this decides, and every
 * answer, refusal and error is written to assistant_events.
 */
class ToolRegistry
{
    private const NOT_ALLOWED = 'المستخدم ليس لديه صلاحية لهذا الطلب.';

    private const OWN_SEARCH = [
        'employee' => ['search_employees', 'name'],
        'project' => ['search_projects', 'name'],
        'client_request' => ['search_client_requests', 'client_name'],
    ];

    public function __construct(
        private readonly Toolbox $toolbox,
        private readonly ActionService $actions,
        private readonly EventLog $log,
        private readonly SystemPrompt $prompt,
    ) {}

    /** Who a name may belong to. */
    private const PEOPLE = ['employee', 'client', 'broker'];

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> what the model reads. With "answer", that text goes to the user
     *                              as it is and the model is not asked again.
     */
    public function call(string $name, array $arguments, Turn $turn, Viewer $viewer, ?Asked $asked = null): array
    {
        $startedAt = microtime(true);
        // These have a tool of their own. The model looks for them among the other records too.
        if ($name === 'find_records' && isset(self::OWN_SEARCH[$arguments['type'] ?? null])) {
            [$name, $param] = self::OWN_SEARCH[$arguments['type']];
            $arguments = array_filter([$param => $arguments['name'] ?? null]);
        }
        $leaves = $name === 'search_employees' || ($name === 'find_records' && str_starts_with((string) ($arguments['type'] ?? ''), 'leave_')) ? GetLeavesTool::meantBy($asked?->ask ?? $this->question($turn)) : null;
        if ($leaves !== null) {
            [$name, $arguments] = ['get_leaves', array_filter([...$leaves, 'employee_name' => str_contains((string) ($arguments['name'] ?? ''), ' ') ? $arguments['name'] : null])];
        }
        // "Is Fatma on leave today": her leaves, and not when she came.
        if (in_array($name, ['search_employees', 'get_attendance'], true) && filled($who = $arguments['employee_name'] ?? $arguments['name'] ?? null) && GetLeavesTool::isOnOne($asked?->ask ?? $this->question($turn))) {
            [$name, $arguments] = ['get_leaves', ['employee_name' => $who]];
        }
        $asksForDay = $name === 'search_employees' ? GetAttendanceTool::meantBy($asked?->ask ?? $this->question($turn)) : null;
        if ($asksForDay !== null) {
            [$name, $arguments] = ['get_attendance', array_filter([...$asksForDay, 'employee_name' => $arguments['name'] ?? null])];
        }
        $record = fn (ToolOutcome $outcome, ?string $reason = null, ?int $rows = null, ?array $kept = null) => $this->log
            ->write($turn, $name, $outcome, $kept ?? $arguments, $startedAt, $reason, $rows);

        $tool = $this->toolbox->find($name);

        // Answers the same as a missing permission, so the model can't find out what exists.
        if ($tool === null) {
            $record(ToolOutcome::REFUSED, 'unknown tool');

            return ['error' => 'not_allowed', 'message' => self::NOT_ALLOWED];
        }

        $validator = Validator::make($arguments, $tool->rules());
        if ($validator->fails()) {
            $record(ToolOutcome::INVALID, $validator->errors()->first());

            return ['error' => 'invalid_arguments', 'message' => implode(' ', $validator->errors()->all())];
        }

        // "Take away her right to edit": the model may take it for some other change of hers.
        if ($tool instanceof WriteTool && $this->prompt->isClosed($asked?->ask ?? $this->question($turn))) {
            $record(ToolOutcome::REFUSED, 'not from the chat');

            return ['error' => 'not_allowed', 'message' => __('assistant.not_from_chat'), ...$this->answer($viewer, __('assistant.not_from_chat'))];
        }

        $arguments = $tool instanceof WriteTool ? $this->actions->inChat($tool, $validator->validated(), $turn, $asked) : $validator->validated();

        if ($tool instanceof ChangeRecordTool) {
            $arguments = $tool->ofItsKind($arguments, $viewer, $asked?->ask ?? $this->actions->lastSaid($turn->conversation_id), fn (array $other) => $this->toolbox->allows($tool, $other));
        }

        if ($tool instanceof ChangeRecordTool && ChangeRecordTool::isOfAnother($arguments, $asked?->ask ?? $this->actions->lastSaid($turn->conversation_id))) {
            $record(ToolOutcome::REFUSED, 'not from the chat');

            return ['error' => 'not_allowed', 'message' => __('assistant.not_from_chat'), ...$this->answer($viewer, __('assistant.not_from_chat'))];
        }

        // Checked again here, at the moment of the call.
        if (! $this->toolbox->allows($tool, $arguments)) {
            $record(ToolOutcome::REFUSED, 'missing permission', null, $arguments);

            return [
                'error' => 'not_allowed',
                'message' => self::NOT_ALLOWED,
                ...$this->answer($viewer, $this->toolbox->refusal($tool, $arguments)),
            ];
        }

        try {
            if ($tool instanceof Tidies) {
                $arguments = $tool->tidy($arguments, $viewer, $asked?->ask ?? $this->question($turn));
            }
            if ($tool instanceof WriteTool) {
                return $this->propose($tool, $arguments, $turn, $viewer, $record, $asked);
            }

            $result = $tool->run($arguments, $viewer);
        } catch (NotReady $e) {
            $record(ToolOutcome::ASKED, null, null, $arguments);

            return ['error' => 'not_ready', 'message' => $e->getMessage(), ...$this->answer($viewer, $e->getMessage())];
        } catch (Throwable $e) {
            report($e);
            $record(ToolOutcome::FAILED, $e::class);

            return [
                'error' => 'failed',
                'message' => 'حصل خطأ في التنفيذ.',
                ...$this->answer($viewer, $tool instanceof WriteTool
                    ? __('assistant.action_failed')
                    : __('assistant.failed', ['what' => __("assistant.what.{$name}")])),
            ];
        }

        // "Move Layla to Jeddah": it looks her up first, and must go on to the change.
        $question = $asked?->ask ?? $this->question($turn);
        $isFirst = $asked?->isFirst ?? Event::query()->where('turn_id', $turn->id)->doesntExist();
        $next = $isFirst ? $this->prompt->afterLookingUp($question, $asked) : null;
        $record(ToolOutcome::ALLOWED, null, $result->total, $arguments);
        $other = $result->total === 0 ? $this->moves($name, $arguments, $question) ?? $this->elsewhere($name, $arguments, $viewer) : null;
        if ($other !== null) {
            return $this->call(...$other, turn: $turn, viewer: $viewer, asked: $asked);
        }

        if ($next !== null && $result->total > 0 && ($asked?->do === 'edit' || $this->prompt->givesValue($question))) {
            // With the rows it answers with the old value, or that there is none.
            return ['total' => $result->total, 'next' => $next];
        }

        $fields = array_keys(array_filter($tool->fields(), fn (bool $mayLeave) => $mayLeave || ! $viewer->leavesServer));
        $rows = array_map(
            fn (array $row) => array_filter(array_intersect_key($row, array_flip($fields)), fn ($value) => $value !== null),
            $result->rows,
        );

        return [
            'total' => $result->total,
            'shown' => count($rows),
            ...$result->summary,
            ...($result->note === null ? [] : ['note' => __("assistant.note.{$result->note}")]),
            'rows' => $rows,
            ...($next !== null
                ? ['next' => $next]
                : $this->answer($viewer, $this->write($tool, $arguments, $result))),
        ];
    }

    /**
     * "Sami Jeddah", and nothing else, when he is not there yet: where he is to be.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{name: string, arguments: array<string, mixed>}|null
     */
    private function moves(string $name, array $arguments, string $question): ?array
    {
        $words = fn (string $text) => collect(preg_split('/\s+/u', Words::plain($text)))->filter()->sort()->values()->all();
        if ($name !== 'search_employees' || blank($arguments['name'] ?? null) || blank($arguments['branch'] ?? null) || $words($arguments['name'].' '.$arguments['branch']) !== $words($question)) {
            return null;
        }

        $change = ['action' => 'edit', 'type' => 'employee', 'name' => $arguments['name'], 'values' => ['branch' => $arguments['branch']]];
        $tool = $this->toolbox->find('change_record');

        return $tool !== null && $this->toolbox->allows($tool, $change) ? ['name' => 'change_record', 'arguments' => $change] : null;
    }

    /**
     * "The phone of Mahmoud": no employee, but a client. "Show me Palm Tower", "the manager of Palm Tower": a
     * project. Only where the user may look too.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{name: string, arguments: array<string, mixed>}|null
     */
    private function elsewhere(string $name, array $arguments, Viewer $viewer): ?array
    {
        $person = $arguments['name'] ?? null;
        $type = $name === 'search_employees' ? 'employee' : $arguments['type'] ?? null;
        if (blank($person) || ! in_array($type, self::PEOPLE, true) || Arr::except($arguments, ['name', 'type']) !== []) {
            return null;
        }
        $ofProject = preg_replace('/^(?:ال)?(?:مديره?|مس[ؤو]+ل|manager of)\s+(?:(?:ال)?مشروع\s+)?(?=\S{2})/u', '', trim($person));
        foreach ([...array_diff(self::PEOPLE, [$type]), 'project'] as $other) {
            $call = match ($other) {
                'employee' => ['name' => 'search_employees', 'arguments' => ['name' => $person]],
                'project' => ['name' => 'search_projects', 'arguments' => ['name' => $ofProject]],
                default => ['name' => 'find_records', 'arguments' => ['type' => $other, 'name' => $person]],
            };
            $tool = $this->toolbox->find($call['name']);
            if ($tool !== null && $this->toolbox->allows($tool, $call['arguments']) && $tool->run($call['arguments'], $viewer)->total > 0) {
                return $call;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function propose(WriteTool $tool, array $arguments, Turn $turn, Viewer $viewer, Closure $record, ?Asked $asked): array
    {
        if ($viewer->leavesServer) {
            $record(ToolOutcome::REFUSED, 'model outside');

            return ['error' => 'not_allowed', 'message' => 'التعديل غير متاح مع هذا الموديل.'];
        }

        if (Action::query()->where('turn_id', $turn->id)->exists()) {
            $record(ToolOutcome::REFUSED, 'one card at a time');

            return ['error' => 'not_allowed', 'message' => 'عملية واحدة في كل مرة.', 'answer' => __('assistant.one_at_a_time')];
        }

        try {
            $action = $this->actions->propose($tool, $arguments, $turn, $viewer, $refused, $asked);
        } catch (NotReady $e) {
            $record(ToolOutcome::ASKED, $this->refusals($e->refused), null, $arguments);

            return ['error' => 'not_ready', 'message' => $e->getMessage(), 'answer' => $e->getMessage()];
        }

        $record(ToolOutcome::PROPOSED, $this->refusals($refused), null, $arguments);

        return [
            'message' => 'ظهر كارت تأكيد للمستخدم. لم يُنفذ شيء بعد.',
            'answer' => __('assistant.confirm_card'),
            // For the dashboard. The service takes it out before the model reads the rest.
            'card' => $action->present(),
        ];
    }

    private function question(Turn $turn): string
    {
        return (string) Message::query()->where(['turn_id' => $turn->id, 'role' => 'user'])->value('content');
    }

    /** @param  list<string>|null  $refused */
    private function refusals(?array $refused): ?string
    {
        return $refused === null || $refused === [] ? null : 'missing permission: '.implode('; ', $refused);
    }

    /**
     * Our own model is too slow to read the rows and write them out again, so the server does it.
     *
     * @return array{answer?: string}
     */
    private function answer(Viewer $viewer, string $text): array
    {
        return $viewer->leavesServer ? [] : ['answer' => $text];
    }

    /** @param  array<string, mixed>  $arguments */
    private function write(Tool $tool, array $arguments, ToolResult $result): string
    {
        $shown = count($result->rows);

        return implode("\n", array_filter([
            $tool->heading($arguments, $result),
            $result->total > $shown && $shown > 0
                ? __('assistant.first_rows', ['shown' => $shown, 'total' => $result->total])
                : null,
            ...array_map(fn (array $row) => $tool->line($row), $result->rows),
            $shown === 0 ? __('assistant.nothing') : null,
            $result->note === null ? null : __("assistant.note.{$result->note}"),
        ]));
    }
}
