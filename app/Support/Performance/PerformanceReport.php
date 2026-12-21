<?php

declare(strict_types=1);

namespace App\Support\Performance;

use App\Models\SlowQuery;
use App\Models\SlowRequest;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rankings over slow_requests / slow_queries, shared by `php artisan perf:top`
 * and GET /perf/report.
 */
class PerformanceReport
{
    public const SORTS = ['total' => 'total_ms', 'avg' => 'avg_ms', 'max' => 'max_ms', 'count' => 'hits'];

    /**
     * Endpoints that crossed a threshold (sampled rows are left out).
     */
    public function slowEndpoints(CarbonInterface $since, int $limit, string $sort = 'total', ?string $companyId = null): Collection
    {
        return SlowRequest::query()
            ->where('created_at', '>=', $since)
            ->where('sampled', false)
            ->when($companyId, fn ($q, $c) => $q->where('company_id', $c))
            ->groupBy('method', 'route')
            ->select([
                'method',
                'route',
                DB::raw('COUNT(*) AS hits'),
                DB::raw('SUM(duration_ms) AS total_ms'),
                DB::raw('ROUND(AVG(duration_ms)) AS avg_ms'),
                DB::raw('MAX(duration_ms) AS max_ms'),
                DB::raw('ROUND(AVG(db_ms)) AS avg_db_ms'),
                DB::raw('ROUND(AVG(query_count)) AS avg_queries'),
                DB::raw('MAX(top_repeated_count) AS max_repeated'),
            ])
            ->orderByDesc(self::SORTS[$sort] ?? 'total_ms')
            ->limit($limit)
            ->get();
    }

    public function slowQueries(CarbonInterface $since, int $limit, string $sort = 'total', ?string $companyId = null): Collection
    {
        return SlowQuery::query()
            ->where('created_at', '>=', $since)
            ->when($companyId, fn ($q, $c) => $q->where('company_id', $c))
            ->groupBy('sql_hash')
            ->select([
                'sql_hash',
                DB::raw('MIN(`sql`) AS sample_sql'),
                DB::raw('MIN(route) AS sample_route'),
                DB::raw('COUNT(*) AS hits'),
                DB::raw('SUM(duration_ms) AS total_ms'),
                DB::raw('ROUND(AVG(duration_ms)) AS avg_ms'),
                DB::raw('MAX(duration_ms) AS max_ms'),
            ])
            ->orderByDesc(self::SORTS[$sort] ?? 'total_ms')
            ->limit($limit)
            ->get();
    }

    /**
     * Typical timings per endpoint, from the random sample of all requests
     * (performance.sample_percent), so fast and slow calls are both counted.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sampledEndpoints(CarbonInterface $since, int $limit, ?string $routeContains = null, ?string $companyId = null): array
    {
        $rows = SlowRequest::query()
            ->where('created_at', '>=', $since)
            ->where('sampled', true)
            ->when($routeContains, fn ($q, $r) => $q->where('route', 'like', '%'.addcslashes($r, '%_\\').'%'))
            ->when($companyId, fn ($q, $c) => $q->where('company_id', $c))
            // Newest rows first, capped so a long window can't load the whole table
            // into memory (at 2% sampling this is several days of traffic).
            ->orderByDesc('id')
            ->limit(20000)
            ->get(['method', 'route', 'duration_ms', 'db_ms', 'query_count']);

        return $rows
            ->groupBy(fn ($r) => $r->method.' '.$r->route)
            ->map(function (Collection $group, string $endpoint): array {
                $durations = $group->pluck('duration_ms')->sort()->values();

                return [
                    'endpoint'    => $endpoint,
                    'samples'     => $durations->count(),
                    'p50_ms'      => $this->percentile($durations, 50),
                    'p95_ms'      => $this->percentile($durations, 95),
                    'max_ms'      => $durations->last(),
                    'avg_db_ms'   => (int) round($group->avg('db_ms')),
                    'avg_queries' => (int) round($group->avg('query_count')),
                ];
            })
            // Rank by time users spend on the endpoint: how often x how long.
            ->sortByDesc(fn (array $r) => $r['samples'] * $r['p50_ms'])
            ->take($limit)
            ->values()
            ->all();
    }

    public static function shortSql(?string $sql, int $limit = 300): string
    {
        return Str::limit(preg_replace('/\s+/', ' ', (string) $sql), $limit);
    }

    private function percentile(Collection $sorted, int $p): int
    {
        if ($sorted->isEmpty()) {
            return 0;
        }

        return (int) $sorted[(int) min($sorted->count() - 1, floor(($p / 100) * $sorted->count()))];
    }
}
