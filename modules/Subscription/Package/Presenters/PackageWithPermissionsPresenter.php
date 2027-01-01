<?php

declare(strict_types=1);

namespace Modules\Subscription\Package\Presenters;

use BasePackage\Shared\Presenters\AbstractPresenter;
use Modules\RoleAndPermission\Services\PermissionLookupService;
use Modules\Subscription\Package\Models\Package;
use Modules\RoleAndPermission\Models\Permission;
use Modules\RoleAndPermission\Services\PermissionLabel;

class PackageWithPermissionsPresenter extends AbstractPresenter
{
    public function __construct(private Package $package)
    {
    }

    protected function present(bool $isListing = false): array
    {
        $permissions = app(PermissionLookupService::class)->getPermissionsForPackage($this->package->id);
        $held = $this->package->permissions()->get()->keyBy('name');
        $modified = $permissions->map(fn (Permission $permission) => [
            'id' => $permission->id,
            ...(new PermissionLabel($permission->name))->toArray(),
            'is_active' => $held->has($permission->name),
            'limit' => $held->get($permission->name)?->pivot?->limit ?? 0,
        ]);

        return [
            'id' => $this->package->id,
            'name' => $this->package->name,
            'permissions' => PermissionLabel::tree($modified),
        ];
    }
}
