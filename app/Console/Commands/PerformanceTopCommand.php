<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Performance\PerformanceReport;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Ranks the slowest endpoints / queries recorded by PerformanceMonitorMiddleware.
 *
 *   php artisan perf:top                    endpoints, last 24h, by total time
 *   php artisan perf:top --sort=avg         ... by average duration
 *   php artisan perf:top --queries          slowest SQL statements
 *   php artisan perf:top --hours=168 --company=<id> --limit=50
 */
class PerformanceTopCommand extends Command
{
    protected $signature = 'perf:top
        {--hours=24 : Look back this many hours}
        {--limit=20 : Rows to show}
        {--sort=total : total | avg | max | count}
        {--company= : Only this company (tenant) id}
        {--queries : Rank SQL statements instead of endpoints}';

    protected $description = 'Rank the slowest API endpoints (or SQL queries) recorded in slow_requests / slow_queries';

    public function handle(): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $limit = max(1, (int) $this->option('limit'));
        $sort  = (string) $this->option('sort');

        return $this->option('queries')
            ? $this->queries($since, $limit, $sort)
            : $this->endpoints($since, $limit, $sort);
    }

    private function endpoints($since, int $limit, string $sort): int
    {
        $rows = app(PerformanceReport::class)->slowEndpoints($since, $limit, $sort, $this->option('company') ?: null);

        if ($rows->isEmpty()) {
            $this->info('No slow requests recorded in this window.');

            return self::SUCCESS;
        }

        $this->table(
            ['Endpoint', 'Hits', 'Total s', 'Avg ms', 'Max ms', 'Avg DB ms', 'Avg queries', 'Max same query'],
            $rows->map(fn ($r) => [
                $r->method . ' ' . $r->route,
                $r->hits,
                round($r->total_ms / 1000, 1),
                $r->avg_ms,
                $r->max_ms,
                $r->avg_db_ms,
                $r->avg_queries,
                $r->max_repeated,
            ])->all(),
        );

        $this->line('Only requests over ' . config('performance.slow_request_ms') . ' ms or '
            . config('performance.max_queries') . ' queries are recorded. "Max same query" > 10 usually means N+1.');

        return self::SUCCESS;
    }

    private function queries($since, int $limit, string $sort): int
    {
        $rows = app(PerformanceReport::class)->slowQueries($since, $limit, $sort, $this->option('company') ?: null);

        if ($rows->isEmpty()) {
            $this->info('No slow queries recorded in this window.');

            return self::SUCCESS;
        }

        $this->table(
            ['SQL', 'Seen on', 'Hits', 'Total s', 'Avg ms', 'Max ms'],
            $rows->map(fn ($r) => [
                Str::limit(preg_replace('/\s+/', ' ', (string) $r->sample_sql), 120),
                $r->sample_route,
                $r->hits,
                round($r->total_ms / 1000, 1),
                $r->avg_ms,
                $r->max_ms,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
