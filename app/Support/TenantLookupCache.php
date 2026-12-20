<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Stancl\Tenancy\Contracts\Tenant;
use Stancl\Tenancy\Resolvers\RequestDataTenantResolver;

/**
 * Cached lookups done on every API request before the controller runs:
 *  - X-Domain header -> company id (DomainToTenantMiddleware)
 *  - X-Tenant header -> company model (stancl RequestDataTenantResolver)
 *
 * Only plain data is kept in the cache store (Redis), never in PHP statics, so nothing leaks
 * between Octane requests.
 */
class TenantLookupCache
{
    public const DOMAIN_TTL = 3600;

    private const MISSING = '';

    public static function domainKey(string $domain): string
    {
        return 'tenant_domain:'.strtolower(trim($domain));
    }

    /**
     * @param  Closure(): ?string  $resolve  database lookup, returns the company id or null
     */
    public static function companyIdForDomain(string $domain, Closure $resolve): ?string
    {
        $companyId = Cache::remember(
            self::domainKey($domain),
            self::DOMAIN_TTL,
            fn () => $resolve() ?? self::MISSING,
        );

        return $companyId === self::MISSING ? null : (string) $companyId;
    }

    public static function forgetDomain(?string $domain): void
    {
        if ($domain === null || $domain === '') {
            return;
        }

        self::forgetNowAndAfterCommit(fn () => Cache::forget(self::domainKey($domain)));
    }

    public static function forgetTenant(Tenant $tenant): void
    {
        self::forgetNowAndAfterCommit(fn () => app(RequestDataTenantResolver::class)->invalidateCache($tenant));
    }

    /**
     * Forget now, and again after the surrounding transaction commits: a request that reads the
     * database in between would otherwise cache the old row again.
     */
    private static function forgetNowAndAfterCommit(Closure $forget): void
    {
        $forget();

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($forget);
        }
    }
}
