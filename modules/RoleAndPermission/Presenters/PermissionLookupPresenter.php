<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Presenters;

use Illuminate\Support\Collection;
use Modules\RoleAndPermission\Models\Permission;
use Modules\RoleAndPermission\Services\PermissionLabel;

class PermissionLookupPresenter
{
    public function present(Collection $permissions): array
    {
        return PermissionLabel::tree($permissions->map(fn (Permission $permission) => [
            'id' => $permission->id,
            ...(new PermissionLabel($permission->name))->toArray(),
        ]));
    }
}
