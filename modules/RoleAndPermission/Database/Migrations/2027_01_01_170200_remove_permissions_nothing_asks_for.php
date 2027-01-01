<?php

use Illuminate\Database\Migrations\Migration;
use Modules\RoleAndPermission\Services\PermissionRollout;

/**
 * No route, screen or service asks for these. `permissions:restore` puts one back with the roles that held it.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRollout::class)->remove($this->names());
    }

    public function down(): void
    {
        app(PermissionRollout::class)->restore($this->names());
    }

    /** @return list<string> */
    private function names(): array
    {
        return [
            'settings.audit-list*audit-list.list',
            'human-resources.organization-list*branch.create',
            'settings.program-settings*country.view',
            'settings.program-settings*country.create',
            'settings.program-settings*country.update',
            'settings.program-settings*country.delete',
            'settings.program-settings*country.export',
            'settings.program-settings*state.view',
            'settings.program-settings*state.list',
            'settings.program-settings*state.create',
            'settings.program-settings*state.update',
            'settings.program-settings*state.delete',
            'settings.program-settings*state.export',
            'settings.program-settings*city.view',
            'settings.program-settings*city.list',
            'settings.program-settings*city.create',
            'settings.program-settings*city.update',
            'settings.program-settings*city.delete',
            'settings.program-settings*city.export',
            'program-management.users*sub-entity-records.list',
            'program-management.users*sub-entity-records.export',
        ];
    }
};
