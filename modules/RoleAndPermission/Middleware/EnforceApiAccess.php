<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\RoleAndPermission\Access\AccessRefusals;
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
 * has its own switch, so that one of them can be off alone. A check that is off still says who it would refuse: see AccessRefusals.
 */
class EnforceApiAccess
{
    public function __construct(
        private readonly ApiAccessRules $rules,
        private readonly ApiAccess $access,
        private readonly CompanyRecords $records,
        private readonly AccessRefusals $refusals,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $this->rules->covers($route)) {
            return $next($request);
        }

        $rule = $this->rules->hasOwnPermission($route) ? null : ($this->rules->for($route) ?? ['closed']);

        $user = auth('api')->user();
        if ($user instanceof User && ! in_array('public', $rule ?? [], true)) {
            $this->check(
                $request, AccessRefusals::COMPANY, (bool) config('company_records.enforced', true),
                fn (Request $asked) => $this->records->allOfCaller($asked, $user), $rule ?? ['company'],
            );
        }

        if ($rule !== null) {
            $this->check(
                $request, AccessRefusals::RULE, $this->rules->enforced($route),
                fn (Request $asked) => $this->access->allows($asked, $rule), $rule,
            );
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->refusals->write($request);
    }

    /**
     * @param  Closure(Request): bool  $allows
     * @param  list<string>  $rule
     */
    private function check(Request $request, string $kind, bool $enforced, Closure $allows, array $rule): void
    {
        if (! $enforced) {
            $this->refusals->watch($request, $kind, $allows);

            return;
        }

        if (! $allows($request)) {
            $this->refusals->add($request, $kind, blocked: true);
            throw UnauthorizedException::forPermissions($rule);
        }
    }
}
