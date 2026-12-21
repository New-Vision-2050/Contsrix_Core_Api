<?php

declare(strict_types=1);

namespace App\Support\Performance;

use App\Models\SlowQuery;
use App\Models\SlowRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Collects timing for one HTTP request or one queued job.
 *
 * Bound as `scoped`, so Octane and the queue worker get a fresh instance for
 * every request/job. Recording a query is a few array writes; nothing touches
 * the database unless a threshold is crossed, and then only in persist(),
 * which the middleware calls from terminate() (after the response is sent).
 */
final class PerformanceRecorder
{
    private const MAX_SLOW_QUERIES = 50;

    private const MAX_DISTINCT_SQL = 300;

    private bool $active = false;

    private float $startedAt = 0.0;

    private int $queryCount = 0;

    private float $queryMs = 0.0;

    /** @var list<array{sql: string, ms: float, connection: string}> */
    private array $slowQueries = [];

    /** @var array<string, array{0: int, 1: float}> sql => [count, total ms] */
    private array $sqlStats = [];

    /** @var array<string, mixed>|null */
    private ?array $pendingRequest = null;

    private ?string $route = null;

    private ?string $companyId = null;

    /** @var array<int, array{0: string, 1: float, 2: float, 3: int}> name, ms, db ms, queries */
    private array $segments = [];

    public function start(): bool
    {
        if ($this->active || ! config('performance.enabled', true)) {
            return false;
        }

        $this->active      = true;
        $this->startedAt   = microtime(true);
        $this->queryCount  = 0;
        $this->queryMs     = 0.0;
        $this->slowQueries = [];
        $this->sqlStats    = [];
        $this->pendingRequest = null;
        $this->segments    = [];

        return true;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function recordQuery(QueryExecuted $event): void
    {
        if (! $this->active) {
            return;
        }

        $ms = (float) $event->time;

        $this->queryCount++;
        $this->queryMs += $ms;

        $sql = $event->sql;

        if (isset($this->sqlStats[$sql])) {
            $this->sqlStats[$sql][0]++;
            $this->sqlStats[$sql][1] += $ms;
        } elseif (count($this->sqlStats) < self::MAX_DISTINCT_SQL) {
            $this->sqlStats[$sql] = [1, $ms];
        }

        if ($ms >= (int) config('performance.slow_query_ms', 300)
            && count($this->slowQueries) < self::MAX_SLOW_QUERIES) {
            $this->slowQueries[] = [
                'sql'        => $sql,
                'ms'         => $ms,
                'connection' => (string) $event->connectionName,
            ];
        }
    }

    /**
     * Time one part of a request; it shows up as its own entry in the
     * Server-Timing header (e.g. "present;dur=812.4;desc=\"db 40ms, 12 q\"").
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public function measure(string $name, callable $callback): mixed
    {
        if (! $this->active) {
            return $callback();
        }

        $startedAt = microtime(true);
        $queryMs = $this->queryMs;
        $queryCount = $this->queryCount;

        try {
            return $callback();
        } finally {
            $this->segments[] = [
                $name,
                (microtime(true) - $startedAt) * 1000,
                $this->queryMs - $queryMs,
                $this->queryCount - $queryCount,
            ];
        }
    }

    /**
     * @return array<int, array{0: string, 1: float, 2: float, 3: int}>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    public function elapsedMs(): float
    {
        return (microtime(true) - $this->startedAt) * 1000;
    }

    public function queryCount(): int
    {
        return $this->queryCount;
    }

    public function queryMs(): float
    {
        return $this->queryMs;
    }

    /**
     * Stop recording and keep what needs saving. Cheap: no I/O.
     *
     * @param  array{method: string, route: string, path: ?string, status: ?int, company_id: ?string, user_id: ?string}  $context
     */
    public function finish(array $context): void
    {
        if (! $this->active) {
            return;
        }

        $this->active = false;

        $durationMs = (int) round($this->elapsedMs());
        $this->route     = Str::limit($context['route'], 255, '');
        $this->companyId = $context['company_id'];

        $isSlow    = $durationMs >= (int) config('performance.slow_request_ms', 1000);
        $tooChatty = $this->queryCount > (int) config('performance.max_queries', 200);

        $sampled = ! $isSlow && ! $tooChatty && $this->isSampled();

        if (! $isSlow && ! $tooChatty && ! $sampled) {
            return;
        }

        [$topSql, $topCount, $topMs] = $this->mostRepeatedQuery();

        $this->pendingRequest = [
            'method'          => $context['method'],
            'route'           => $this->route,
            'path'            => $context['path'] !== null ? Str::limit($context['path'], 500, '') : null,
            'response_status' => $context['status'],
            'duration_ms'     => $durationMs,
            'db_ms'           => (int) round($this->queryMs),
            'query_count'     => $this->queryCount,
            'top_repeated_sql'      => $topSql !== null ? Str::limit($topSql, 2000, '') : null,
            'top_repeated_count'    => $topCount,
            'top_repeated_ms'       => (int) round($topMs),
            'company_id'      => $context['company_id'],
            'user_id'         => $context['user_id'],
            'sampled'         => $sampled,
        ];
    }

    /**
     * Write whatever crossed a threshold. Safe to call more than once.
     */
    public function persist(): void
    {
        $request = $this->pendingRequest;
        $queries = $this->slowQueries;

        $this->pendingRequest = null;
        $this->slowQueries    = [];

        if ($request === null && $queries === []) {
            return;
        }

        try {
            $now = now();

            if ($request !== null) {
                SlowRequest::query()->insert($request + ['created_at' => $now]);
            }

            if ($queries !== []) {
                SlowQuery::query()->insert(array_map(fn (array $q) => [
                    'route'       => $this->route,
                    'sql_hash'    => md5($q['sql']),
                    'sql'         => Str::limit($q['sql'], 8000, ''),
                    'duration_ms' => (int) round($q['ms']),
                    'connection'  => Str::limit($q['connection'], 64, ''),
                    'company_id'  => $this->companyId,
                    'created_at'  => $now,
                ], $queries));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to store performance log', ['message' => $e->getMessage()]);
        }
    }

    private function isSampled(): bool
    {
        $percent = (float) config('performance.sample_percent', 0);

        return $percent > 0 && mt_rand(1, 10000) <= $percent * 100;
    }

    /**
     * @return array{0: ?string, 1: int, 2: float}
     */
    private function mostRepeatedQuery(): array
    {
        $topSql   = null;
        $topCount = 0;
        $topMs    = 0.0;

        foreach ($this->sqlStats as $sql => [$count, $ms]) {
            if ($count > $topCount) {
                $topSql   = $sql;
                $topCount = $count;
                $topMs    = $ms;
            }
        }

        return $topCount > 1 ? [$topSql, $topCount, $topMs] : [null, 0, 0.0];
    }
}
