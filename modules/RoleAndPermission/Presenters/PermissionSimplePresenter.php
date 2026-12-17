<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Presenters;

/**
 * Same as PermissionPresenter without user_count, which costs one users
 * query per permission.
 */
class PermissionSimplePresenter extends PermissionPresenter
{
    protected bool $withUserCount = false;
}
