<?php

declare(strict_types=1);

namespace Modules\Assistant\Commands;

use Illuminate\Console\Command;
use Modules\Assistant\Models\Event;
use Modules\Assistant\Models\Turn;

/**
 * How the assistant did lately, as numbers only: it is printed in the deploy log, which is public.
 */
class ReportCommand extends Command
{
    protected $signature = 'assistant:report {--hours=24}';

    protected $description = 'Counts and answer times of the dashboard assistant';

    public function handle(): int
    {
        $since = now()->subHours((int) $this->option('hours'));

        $turns = Turn::query()->withoutTenancy()->where('created_at', '>=', $since)->get(['status', 'created_at', 'updated_at']);
        foreach ($turns->groupBy(fn (Turn $turn) => $turn->status->value) as $status => $group) {
            $seconds = $group->map(fn (Turn $turn) => $turn->created_at->diffInSeconds($turn->updated_at))->sort()->values();
            $this->line(sprintf('Assistant: %d %s, median %ds, slowest %ds', $group->count(), $status, $seconds->median(), $seconds->last()));
        }

        Event::query()->withoutTenancy()->where('created_at', '>=', $since)
            ->selectRaw('tool, outcome, count(*) as calls')->groupBy('tool', 'outcome')->toBase()->get()
            ->each(fn (object $row) => $this->line("Assistant: {$row->tool} {$row->outcome} {$row->calls}"));

        return self::SUCCESS;
    }
}
