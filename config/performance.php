<?php

/*
|--------------------------------------------------------------------------
| Performance monitoring (slow requests / slow queries)
|--------------------------------------------------------------------------
|
| Every HTTP request and queued job is timed in memory. Only the ones that
| cross a threshold are written to the `slow_requests` / `slow_queries`
| tables, after the response has been sent, so normal requests pay only a
| few counters. Rank them with:  php artisan perf:top  (see --help).
|
*/

return [

    'enabled' => (bool) env('PERF_MONITOR_ENABLED', true),

    // A request/job slower than this (ms) is stored in slow_requests.
    'slow_request_ms' => (int) env('PERF_SLOW_REQUEST_MS', 1000),

    // A single SQL query slower than this (ms) is stored in slow_queries.
    'slow_query_ms' => (int) env('PERF_SLOW_QUERY_MS', 300),

    // A request running more queries than this is stored even if it was fast
    // (usually an N+1 problem that will get slower as data grows).
    'max_queries' => (int) env('PERF_MAX_QUERIES', 200),

    // Adds `Server-Timing: app;dur=..., db;dur=...` so the browser's Network tab
    // shows backend and DB time for each call.
    'server_timing_header' => (bool) env('PERF_SERVER_TIMING', true),

    // Also store this percent of ALL requests (flagged sampled) so typical
    // timings per endpoint can be read, not only the slow ones. 0 disables.
    'sample_percent' => (float) env('PERF_SAMPLE_PERCENT', 2),

    // GET /perf/report needs the X-Perf-Token header to equal this. Empty: the
    // endpoint answers 404.
    'report_token' => (string) env('PERF_REPORT_TOKEN', ''),

    // Rows older than this are deleted by the scheduled model:prune.
    'retention_days' => (int) env('PERF_RETENTION_DAYS', 14),

    'excluded_paths' => [
        'up',
        'api/health',
        'telescope/*',
        'broadcasting/*',
    ],

];
