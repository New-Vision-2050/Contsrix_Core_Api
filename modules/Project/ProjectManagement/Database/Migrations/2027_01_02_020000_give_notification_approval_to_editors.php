<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Project\ProjectManagement\Services\ProjectPermissionLabels;

/**
 * Approving and rejecting a maintenance notification have permissions of their own. The project roles that may edit a
 * notification get them, and the owner of the project can take them away on the roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A new database has no permissions yet: the seeder adds them all.
        if (! DB::table('project_permissions')->exists()) {
            return;
        }

        $names = [
            config('projectmanagement.permissions.PROJECT_NOTIFICATION_APPROVE'),
            config('projectmanagement.permissions.PROJECT_NOTIFICATION_REJECT'),
        ];
        foreach ($names as $name) {
            $row = ProjectPermissionLabels::row($name);
            DB::table('project_permissions')->insertOrIgnore([
                ...$row, 'id' => (string) Str::uuid(), 'name' => $name,
                'title' => json_encode($row['title'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $permissionIds = DB::table('project_permissions')->whereIn('name', $names)->pluck('id');
        $editors = DB::table('project_role_permissions')
            ->join('project_permissions', 'project_permissions.id', '=', 'project_role_permissions.project_permission_id')
            ->where('project_permissions.name', config('projectmanagement.permissions.PROJECT_NOTIFICATION_UPDATE'))
            ->distinct()->pluck('project_role_permissions.project_role_id');
        foreach ($editors->crossJoin($permissionIds)->chunk(400) as $pairs) {
            DB::table('project_role_permissions')->insertOrIgnore($pairs->map(fn (array $pair) => [
                'project_role_id' => $pair[0], 'project_permission_id' => $pair[1],
                'created_at' => now(), 'updated_at' => now(),
            ])->values()->all());
        }
    }

    public function down(): void
    {
        // Roles may have been edited since, so the permissions stay.
    }
};
