<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Routing\Route;
use Modules\RoleAndPermission\Services\PermissionAudit;

/**
 * Finds a route by "GET company-users/employees" and tells which permissions it accepts.
 */
trait ReadsRoutePermissions
{
    private function audit(): PermissionAudit
    {
        return app(PermissionAudit::class);
    }

    private function route(string $label): Route
    {
        foreach ($this->audit()->apiRoutes() as $route) {
            if ($this->audit()->label($route) === $label) {
                return $route;
            }
        }

        $this->fail("No route {$label}");
    }

    /** @return list<string> the permission names the route accepts, any one of them */
    private function accepted(string $label): array
    {
        return $this->audit()->permissionsOf($this->route($label)) ?? [];
    }
}
