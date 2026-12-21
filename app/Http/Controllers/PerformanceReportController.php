<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Performance\PerformanceReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /perf/report — the perf:top rankings as JSON, for reading production
 * timings without shell access. Needs the X-Perf-Token header to match
 * PERF_REPORT_TOKEN; answers 404 when that is not set.
 *
 *   ?hours=24&limit=20&sort=total|avg|max|count&route=records/list&company=<id>
 */
class PerformanceReportController
{
    public function __invoke(Request $request, PerformanceReport $report): JsonResponse
    {
        $token = (string) config('performance.report_token');
        if ($token === '') {
            abort(404);
        }
        if (! hash_equals($token, (string) $request->header('X-Perf-Token'))) {
            abort(403);
        }

        $hours   = min(24 * 14, max(1, (int) $request->query('hours', 24)));
        $limit   = min(100, max(1, (int) $request->query('limit', 20)));
        $sort    = array_key_exists((string) $request->query('sort'), PerformanceReport::SORTS) ? (string) $request->query('sort') : 'total';
        $route   = $request->query('route') !== null ? (string) $request->query('route') : null;
        $company = $request->query('company') !== null ? (string) $request->query('company') : null;
        $since   = now()->subHours($hours);

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'hours'        => $hours,
            'thresholds'   => [
                'slow_request_ms' => (int) config('performance.slow_request_ms'),
                'slow_query_ms'   => (int) config('performance.slow_query_ms'),
                'max_queries'     => (int) config('performance.max_queries'),
                'sample_percent'  => (float) config('performance.sample_percent'),
            ],
            // Random sample of all requests: typical (p50) and worst-case (p95) times.
            'sampled_endpoints' => $report->sampledEndpoints($since, $limit, $route, $company),
            // Requests that crossed slow_request_ms or max_queries.
            'slow_endpoints' => $report->slowEndpoints($since, $limit, $sort, $company)
                ->when($route, fn ($rows) => $rows->filter(fn ($r) => str_contains($r->route, $route))->values()),
            'slow_queries' => $report->slowQueries($since, $limit, $sort, $company)
                ->map(fn ($r) => [
                    'sql'      => PerformanceReport::shortSql($r->sample_sql),
                    'route'    => $r->sample_route,
                    'hits'     => (int) $r->hits,
                    'total_ms' => (int) $r->total_ms,
                    'avg_ms'   => (int) $r->avg_ms,
                    'max_ms'   => (int) $r->max_ms,
                ]),
        ]);
    }
}
