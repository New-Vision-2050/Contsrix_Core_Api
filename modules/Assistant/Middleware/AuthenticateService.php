<?php

declare(strict_types=1);

namespace Modules\Assistant\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the assistant service knows this secret.
 */
class AuthenticateService
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('assistant.service_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Assistant-Secret')), 401);

        return $next($request);
    }
}
