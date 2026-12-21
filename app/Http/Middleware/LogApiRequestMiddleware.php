<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ApiRequestLogService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class LogApiRequestMiddleware
{
    private const DURATION_ATTRIBUTE = 'api_request_log.duration_ms';

    public function __construct(
        private readonly ApiRequestLogService $logService,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldLog($request)) {
            return $next($request);
        }

        $startedAt = microtime(true);
        $response  = $next($request);

        // The insert (with up to 64KB of response body) is done in terminate(),
        // after the response has been sent, so the client does not wait for it.
        $request->attributes->set(self::DURATION_ATTRIBUTE, (int) round((microtime(true) - $startedAt) * 1000));

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $durationMs = $request->attributes->get(self::DURATION_ATTRIBUTE);

        if ($durationMs === null) {
            return;
        }

        $this->logService->store($request, $response, (int) $durationMs);
    }

    private function shouldLog(Request $request): bool
    {
        if (! config('api_request_log.enabled', true)) {
            return false;
        }

        if (! $request->is('api/*')) {
            return false;
        }

        $path = $request->path();

        foreach (config('api_request_log.excluded_paths', []) as $excluded) {
            if (str_contains(rtrim($excluded, '*'), '*')) {
                // A wildcard inside the pattern, e.g. "api/*/inbox-counts".
                if (Str::is($excluded, $path)) {
                    return false;
                }
            } elseif (str_ends_with($excluded, '/*')) {
                $prefix = rtrim($excluded, '/*');
                if (str_starts_with($path, $prefix)) {
                    return false;
                }
            } elseif ($path === $excluded) {
                return false;
            }
        }

        return true;
    }
}
