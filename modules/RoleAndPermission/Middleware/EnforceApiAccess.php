<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs last on every API route, just before its controller. A route that asks for a permission itself goes on; any other needs an access
 * rule that the request fits, and a route without a rule is refused. See config/api_access.php.
 */
class EnforceApiAccess
{
    public function __construct(
        private readonly ApiAccessRules $rules,
        private readonly ApiAccess $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! config('api_access.enforced', true) || ! $this->rules->covers($route) || $this->rules->hasOwnPermission($route)) {
            return $next($request);
        }

        $rule = $this->rules->for($route) ?? ['closed'];

        if (! $this->access->allows($request, $rule)) {
            throw UnauthorizedException::forPermissions($rule);
        }

        return $next($request);
    }
}
