<?php

declare(strict_types=1);

namespace Modules\CompanyUser\Middleware;

use App\Http\Middleware\PermissionMiddleware;
use Closure;
use Illuminate\Http\Request;
use Modules\CompanyUser\Services\Employee\EmployeePermissions;

class EmployeePermissionMiddleware
{
    public function __construct(
        private EmployeePermissions $employeePermissions,
        private PermissionMiddleware $permissionMiddleware,
    ) {}

    public function handle(Request $request, Closure $next, string $action): mixed
    {
        return $this->permissionMiddleware->handle(
            $request,
            $next,
            implode('|', $this->employeePermissions->namesFor($action)),
        );
    }
}
