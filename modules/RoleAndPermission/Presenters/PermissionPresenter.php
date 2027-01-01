<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Presenters;

use Modules\RoleAndPermission\Models\Permission;
use BasePackage\Shared\Presenters\AbstractPresenter;
use Modules\User\Models\User;
use Modules\RoleAndPermission\Services\PermissionLabel;

class PermissionPresenter extends AbstractPresenter
{
    private Permission $permission;

    /**
     * user_count runs one users query per permission, so presenters used for
     * large lists (e.g. /users/me) turn it off.
     */
    protected bool $withUserCount = true;

    public function __construct(Permission $permission)
    {
        $this->permission = $permission;
    }

    protected function present(bool $isListing = false): array
    {
        $data = [
            'id' => $this->permission->id,
            'name' => (new PermissionLabel($this->permission->name))->full(),
            'status' => $this->permission->status,
        ];

        if ($this->withUserCount) {
            $data['user_count'] = $this->getUserCount();
        }

        $data['key'] = $this->permission->key;

        return $data;
    }

    /**
     * Get the count of users who have this permission
     * This counts both directly assigned permissions and permissions via roles
     *
     * @return int
     */
    protected function getUserCount(): int
    {
        // Count users who have this permission directly or through a role
        return User::permission($this->permission->name)->count();
    }
}
