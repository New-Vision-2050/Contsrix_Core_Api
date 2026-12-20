<?php

declare(strict_types=1);

namespace App\Support\Permission;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Spatie's registrar with one cache entry per tenant that can be invalidated for all tenants at once.
 *
 * Roles are tenant-scoped (BelongsToTenant), so the cached "permissions with their roles" list is
 * stored per tenant: spatie.permission.cache.{version}.tenant.{companyId}. Spatie only forgets the
 * key of the tenant that made the change, which left the other tenants (and the central key) stale
 * for up to 24h. Here every forget writes a new random version, so all tenants' entries become
 * unreachable together and expire on their own.
 *
 * The version is a random token, not a counter: if Redis evicts it, a fresh token is generated and
 * no old entry can be read again.
 */
class CachedPermissionRegistrar extends PermissionRegistrar
{
    public const VERSION_KEY = 'spatie.permission.version';

    private ?string $tenantId = null;

    private bool $keyResolved = false;

    /**
     * Point the registrar at a tenant (null = central context).
     */
    public function useTenant(?string $tenantId): void
    {
        if ($this->keyResolved && $tenantId === $this->tenantId) {
            return;
        }

        $this->tenantId = $tenantId;
        $this->keyResolved = false;
        // A collection loaded for another tenant holds that tenant's roles: never reuse it.
        $this->clearPermissionsCollection();
    }

    public function getPermissions(array $params = [], bool $onlyOne = false): Collection
    {
        $this->resolveCacheKey();

        return parent::getPermissions($params, $onlyOne);
    }

    public function forgetCachedPermissions()
    {
        $this->resolveCacheKey();
        $result = parent::forgetCachedPermissions();

        $this->bumpVersion();

        // A request that reads the database before this transaction commits would store the old
        // data under the new version. Bump again once the change is visible to everyone.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->bumpVersion());
        }

        return $result;
    }

    private function bumpVersion(): void
    {
        $this->cache->forever(self::VERSION_KEY, Str::random(12));
        $this->keyResolved = false;
        $this->permissions = null;
    }

    private function resolveCacheKey(): void
    {
        if ($this->keyResolved) {
            return;
        }

        $version = $this->cache->get(self::VERSION_KEY);
        if (! is_string($version) || $version === '') {
            $version = Str::random(12);
            $this->cache->forever(self::VERSION_KEY, $version);
        }

        $this->cacheKey = config('permission.cache.key').'.'.$version
            .($this->tenantId !== null ? '.tenant.'.$this->tenantId : '');
        $this->keyResolved = true;
    }
}
