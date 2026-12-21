<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Performance\PerformanceRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Times every request (total + DB) and stores the slow ones. The DB write is
 * done in terminate(), i.e. after the response has gone out to the client.
 */
class PerformanceMonitorMiddleware
{
    public function __construct(
        private readonly PerformanceRecorder $recorder,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isExcluded($request) || ! $this->recorder->start()) {
            return $next($request);
        }

        $response = $next($request);

        if (config('performance.server_timing_header', true)) {
            $response->headers->set('Server-Timing', sprintf(
                'app;dur=%.1f, db;dur=%.1f;desc="%d queries"',
                $this->recorder->elapsedMs(),
                $this->recorder->queryMs(),
                $this->recorder->queryCount(),
            ).$this->segmentTimings(), false);
            // Without this, cross-origin pages (the web app) see an empty serverTiming.
            $response->headers->set('Timing-Allow-Origin', '*');
        }

        $this->recorder->finish([
            'method'     => $request->method(),
            'route'      => $this->routePattern($request),
            'path'       => $request->path(),
            'status'     => $response->getStatusCode(),
            'company_id' => $this->companyId($request),
            'user_id'    => $this->userId(),
        ]);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->recorder->persist();
    }

    private function isExcluded(Request $request): bool
    {
        $path = $request->path();

        foreach (config('performance.excluded_paths', []) as $excluded) {
            if (str_ends_with($excluded, '/*')) {
                if (str_starts_with($path, substr($excluded, 0, -2))) {
                    return true;
                }
            } elseif ($path === $excluded) {
                return true;
            }
        }

        return false;
    }

    /**
     * Route template (api/v1/users/{id}) so the same endpoint groups together;
     * falls back to the path with ids replaced when no route matched.
     */
    private function routePattern(Request $request): string
    {
        $uri = $request->route()?->uri();

        if (is_string($uri) && $uri !== '') {
            return $uri;
        }

        return (string) preg_replace(
            ['#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?=/|$)#i', '#/\d+(?=/|$)#'],
            ['/{uuid}', '/{id}'],
            $request->path(),
        );
    }

    private function companyId(Request $request): ?string
    {
        try {
            if (function_exists('tenancy') && tenancy()->initialized) {
                return (string) tenant()->getTenantKey();
            }
        } catch (\Throwable) {
            // fall through to the header
        }

        $header = $request->header('X-Tenant');

        return $header !== null && $header !== '' ? substr((string) $header, 0, 64) : null;
    }

    private function userId(): ?string
    {
        try {
            $guard = auth('api');

            // hasUser() only reads what auth already resolved; it never runs a query.
            return $guard->hasUser() ? (string) $guard->id() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function segmentTimings(): string
    {
        $parts = '';
        foreach ($this->recorder->segments() as [$name, $ms, $dbMs, $queries]) {
            $parts .= sprintf(', %s;dur=%.1f;desc="db %.0fms, %d q"', preg_replace('/[^A-Za-z0-9_-]/', '_', $name), $ms, $dbMs, $queries);
        }

        return $parts;
    }
}
