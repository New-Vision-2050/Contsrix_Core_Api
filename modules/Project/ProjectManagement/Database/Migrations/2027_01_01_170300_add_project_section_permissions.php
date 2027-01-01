<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Project\ProjectManagement\Services\ProjectPermissionLabels;

/**
 * Contractors, work orders and safety get their own permissions inside a project.
 * Every existing role gets the new permissions, so nothing changes until a role is edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A new database has no permissions yet: the seeder adds them all.
        if (! DB::table('project_permissions')->exists()) {
            return;
        }

        $names = array_filter(
            (array) config('projectmanagement.permissions', []),
            fn (string $key) => Str::startsWith($key, ['PROJECT_CONTRACTOR_', 'PROJECT_WORK_ORDER_', 'PROJECT_SAFETY_']),
            ARRAY_FILTER_USE_KEY,
        );
        foreach ($names as $name) {
            $row = ProjectPermissionLabels::row($name);
            DB::table('project_permissions')->insertOrIgnore([
                ...$row, 'id' => (string) Str::uuid(), 'name' => $name,
                'title' => json_encode($row['title'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $permissionIds = DB::table('project_permissions')->whereIn('name', $names)->pluck('id');
        DB::table('project_roles')->select('id')->orderBy('id')->chunk(200, function ($roles) use ($permissionIds) {
            DB::table('project_role_permissions')->insertOrIgnore($roles->crossJoin($permissionIds)->map(fn (array $pair) => [
                'project_role_id' => $pair[0]->id, 'project_permission_id' => $pair[1],
                'created_at' => now(), 'updated_at' => now(),
            ])->all());
        });
    }

    public function down(): void
    {
        // Roles may have been edited since, so the permissions stay.
    }
};
