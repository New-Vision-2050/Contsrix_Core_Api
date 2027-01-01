<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use App\Support\Permission\PermissionCheck;
use Illuminate\Support\Facades\Validator;
use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Enums\ToolOutcome;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Turn;
use Throwable;

/**
 * The one door between the model and our data. The model proposes a call, this decides, and every
 * answer, refusal and error is written to assistant_events.
 */
class ToolRegistry
{
    /** @param list<Tool> $tools */
    public function __construct(private readonly array $tools) {}

    /**
     * All tools, whoever asks: one text for everyone stays ready in the model server's memory. Who
     * may use a tool is decided in call(), which answers with a clear "not allowed".
     *
     * @return list<array{name: string, description: string, parameters: array<string, mixed>}>
     */
    public function definitions(): array
    {
        return array_map(
            fn (Tool $tool) => [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => $tool->parameters(),
            ],
            $this->tools,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> what the model reads. With "answer", that text goes to the user
     *                              as it is and the model is not asked again.
     */
    public function call(string $name, array $arguments, Turn $turn, Viewer $viewer): array
    {
        $startedAt = microtime(true);
        $record = fn (ToolOutcome $outcome, ?string $reason = null, ?int $rows = null, ?array $kept = null) => Event::query()->create([
            'company_id' => $turn->company_id,
            'user_id' => $turn->user_id,
            'turn_id' => $turn->id,
            'tool' => mb_substr($name, 0, 64),
            'outcome' => $outcome,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'arguments' => $kept ?? $arguments,
            'row_count' => $rows,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        $tool = collect($this->tools)->first(fn (Tool $tool) => $tool->name() === $name);

        // Checked again here, at the moment of the call. An unknown tool answers the same, so the
        // model can't be used to find out what exists.
        if ($tool === null || ! $this->isAllowed($tool)) {
            $record(ToolOutcome::REFUSED, $tool === null ? 'unknown tool' : 'missing permission');

            return [
                'error' => 'not_allowed',
                'message' => 'المستخدم ليس لديه صلاحية لهذا الطلب.',
                ...($tool === null ? [] : $this->answer($viewer, __('assistant.no_permission', ['what' => __("assistant.what.{$name}")]))),
            ];
        }

        $validator = Validator::make($arguments, $tool->rules());
        if ($validator->fails()) {
            $record(ToolOutcome::INVALID, $validator->errors()->first());

            return ['error' => 'invalid_arguments', 'message' => implode(' ', $validator->errors()->all())];
        }

        try {
            $result = $tool->run($validator->validated(), $viewer);
        } catch (Throwable $e) {
            report($e);
            $record(ToolOutcome::FAILED, $e::class);

            return [
                'error' => 'failed',
                'message' => 'حصل خطأ في قراءة البيانات.',
                ...$this->answer($viewer, __('assistant.failed', ['what' => __("assistant.what.{$name}")])),
            ];
        }

        $record(ToolOutcome::ALLOWED, null, $result->total, $validator->validated());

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
            ...$this->answer($viewer, $this->write($tool, $validator->validated(), $result)),
        ];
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

    private function isAllowed(Tool $tool): bool
    {
        return app(PermissionCheck::class)->allowsAny($tool->permissions());
    }
}
