<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Presenters;

use Modules\RoleAndPermission\Models\Permission;
use Modules\RoleAndPermission\Models\Role;
use BasePackage\Shared\Presenters\AbstractPresenter;
use Modules\RoleAndPermission\Services\PermissionLookupService;
use Modules\RoleAndPermission\Services\PermissionLabel;

class RoleWithPermissionPresenter extends AbstractPresenter
{
    private Role $role;

    public function __construct(Role $role)
    {
        $this->role = $role;
    }

    protected function present(bool $isListing = false): array
    {
        $permissions =app(PermissionLookupService::class)->getPermissionsForCompany();
        $active = $this->role->permissions()->pluck('name')->flip();
        $modified = $permissions->map(fn (Permission $permission) => [
            'id' => $permission->id,
            ...(new PermissionLabel($permission->name))->toArray(),
            'is_active' => $active->has($permission->name),
        ]);

        return [
            'id' => $this->role->id,
            'name' => $this->role->name,
            "permissions" => PermissionLabel::tree($modified)
        ];
    }
}
