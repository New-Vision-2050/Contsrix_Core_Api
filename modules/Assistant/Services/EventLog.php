<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Modules\Assistant\Enums\ToolOutcome;
use Modules\Assistant\Models\Action;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Turn;

/** Every operation the assistant asked for, and how it ended. */
class EventLog
{
    /** @param  array<string, mixed>  $arguments */
    public function write(
        Turn|Action $source,
        string $tool,
        ToolOutcome $outcome,
        array $arguments,
        float $startedAt,
        ?string $reason = null,
        ?int $rows = null,
    ): void {
        Event::query()->create([
            'company_id' => $source->company_id,
            'user_id' => $source->user_id,
            'turn_id' => $source instanceof Turn ? $source->id : $source->turn_id,
            'tool' => mb_substr($tool, 0, 64),
            'outcome' => $outcome,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'arguments' => $arguments,
            'row_count' => $rows,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }
}
