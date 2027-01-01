<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\RoleAndPermission\Access\CompanyRecords;
use Modules\User\Models\User;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs last on every API route, just before its controller. A route that asks for a permission itself goes on; any other needs an access
 * rule that the request fits, and a route without a rule is refused. See config/api_access.php.
 *
 * Whatever the permission, a request that names a record of another company is refused: see CompanyRecords. Each of the two
 * has its own switch, so that one of them can be off alone.
 */
class EnforceApiAccess
{
    public function __construct(
        private readonly ApiAccessRules $rules,
        private readonly ApiAccess $access,
        private readonly CompanyRecords $records,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $this->rules->covers($route)) {
            return $next($request);
        }

        $rule = $this->rules->hasOwnPermission($route) ? null : ($this->rules->for($route) ?? ['closed']);

        $user = auth('api')->user();
        if (config('company_records.enforced', true) && $user instanceof User && ! in_array('public', $rule ?? [], true) && ! $this->records->allOfCaller($request, $user)) {
            throw UnauthorizedException::forPermissions($rule ?? ['company']);
        }

        if ($rule !== null && $this->rules->enforced($route) && ! $this->access->allows($request, $rule)) {
            throw UnauthorizedException::forPermissions($rule);
        }

        return $next($request);
    }
}
