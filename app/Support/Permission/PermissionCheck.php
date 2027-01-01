<?php

declare(strict_types=1);

namespace App\Support\Permission;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Http\Request;
use Modules\Subscription\Package\Models\CompanyPermissionLimit;
use Modules\Subscription\Package\Repositories\CompanyPermissionLimitRepository;
use Spatie\Permission\Exceptions\UnauthorizedException;

/**
 * Asks the route middleware if the signed-in user holds one of the permissions, so the rules for
 * super admins and disabled permissions stay in one place.
 */
class PermissionCheck
{
    /** @param list<string> $names */
    public function allowsAny(array $names): bool
    {
        if ($names === [] || auth()->guest()) {
            return false;
        }

        try {
            return (bool) $this->middleware()->handle(
                Request::create('/'),
                static fn (): bool => true,
                implode('|', $names),
            );
        } catch (UnauthorizedException) {
            return false;
        }
    }

    /** @param list<list<string>> $groups one of each is needed */
    public function allows(array $groups): bool
    {
        return $groups !== [] && collect($groups)->every(fn (array $names) => $this->allowsAny($names));
    }

    /** The middleware counts what it lets through against the company's package. A question uses nothing up. */
    private function middleware(): PermissionMiddleware
    {
        return app(PermissionMiddleware::class, ['companyPermissionLimitRepository' => new class(new CompanyPermissionLimit) extends CompanyPermissionLimitRepository
        {
            public function findByCompanyAndPermission(string $companyId, string $permissionId): ?CompanyPermissionLimit
            {
                return null;
            }
        }]);
    }
}
