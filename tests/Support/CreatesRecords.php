<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\User\Models\User;

/**
 * Tables, projects and their records, for a test with a `$user` of a `$company`. Beside CreatesCompanies.
 */
trait CreatesRecords
{
    protected function hold(string $key): void
    {
        $this->grant($this->user, config("permissions.permissions.{$key}"), $key);
    }

    protected function table(CompanyUserRole $role): string
    {
        $slug = 'table_'.Str::lower(Str::random(8));
        $form = $this->insert('registration_forms', ['name' => '{}', 'slug' => Str::random(8), 'company_user_role_map' => $role->value]);
        $this->insert('sub_entities', [
            'super_entity' => 'users', 'name' => $slug, 'slug' => $slug, 'icon' => 'x', 'main_program_id' => (string) Str::uuid(),
            'default_attributes' => '[]', 'registration_form_id' => $form,
        ]);

        return $slug;
    }

    protected function project(?Company $company = null): string
    {
        return $this->insert('projects', [
            'serial_number' => Str::random(10), 'project_type_id' => 1, 'sub_project_type_id' => 1, 'sub_sub_project_type_id' => 1,
            'company_id' => ($company ?? $this->company)->id, 'status' => 1,
        ]);
    }

    /**
     * Puts the user in the project, with a new role that holds these.
     *
     * @param  list<string>  $keys
     * @return string the role
     */
    protected function member(string $project, array $keys): string
    {
        $role = $this->projectRole($project, $keys);
        $this->insert('project_employees', [
            'project_id' => $project, 'user_id' => $this->user->id, 'project_role_id' => $role, 'company_id' => $this->company->id,
        ]);

        return $role;
    }

    /** @param  list<string>  $keys */
    protected function projectRole(string $project, array $keys): string
    {
        $role = $this->insert('project_roles', ['project_id' => $project, 'name' => 'R', 'slug' => Str::random(8)]);
        foreach ($keys as $key) {
            $name = config("projectmanagement.permissions.{$key}");
            $id = DB::table('project_permissions')->where('name', $name)->value('id')
                ?? $this->insert('project_permissions', ['name' => $name, 'submodule' => 'x', 'action' => 'x']);
            DB::table('project_role_permissions')->insert(['project_role_id' => $role, 'project_permission_id' => $id]);
        }

        return $role;
    }

    protected function notification(string $project): string
    {
        return $this->insert('project_notifications', [
            'company_id' => DB::table('projects')->where('id', $project)->value('company_id'), 'project_id' => $project,
            'notification_number' => Str::random(8), 'created_by_user_id' => (string) Str::uuid(),
        ]);
    }

    protected function task(User $user): string
    {
        return $this->insert('employee_task_requests', [
            'company_id' => $this->company->id, 'user_id' => $user->id, 'serial_number' => Str::random(8), 'title' => 'T',
            'duration_hours' => 1, 'task_date' => '2027-01-05', 'task_latitude' => 1, 'task_longitude' => 1,
        ]);
    }

    protected function file(string $model, string $id, string $collection = 'upload_user'): string
    {
        $row = ['model_type' => $model, 'model_id' => $id, 'collection_name' => $collection, 'name' => 'n', 'file_name' => 'n.pdf', 'disk' => 'local'];
        foreach (['manipulations', 'custom_properties', 'generated_conversions', 'responsive_images'] as $column) {
            $row[$column] = '[]';
        }

        return Schema::getColumnType('media', 'id') === 'char'
            ? $this->insert('media', $row + ['size' => 1])
            : (string) DB::table('media')->insertGetId($row + ['size' => 1]);
    }

    /** @param  array<string, mixed>  $row */
    protected function insert(string $table, array $row): string
    {
        $row = ['id' => (string) Str::uuid()] + $row;
        Schema::withoutForeignKeyConstraints(fn () => DB::table($table)->insert($row));

        return $row['id'];
    }

    /**
     * A row of any table, with something in every column that has to be filled.
     *
     * @param  array<string, mixed>  $values
     */
    protected function row(string $table, array $values): string
    {
        foreach (Schema::getColumns($table) as $column) {
            if ($column['nullable'] || $column['default'] !== null || $column['auto_increment'] || array_key_exists($column['name'], $values)) {
                continue;
            }
            $values[$column['name']] = match (true) {
                $column['name'] === 'id' || $column['type'] === 'char(36)' => (string) Str::uuid(),
                str_contains($column['type'], 'json') => '[]',
                str_starts_with($column['type'], 'enum') => explode("'", $column['type'])[1],
                in_array($column['type_name'], ['date', 'datetime', 'timestamp'], true) => '2027-01-05 08:00:00',
                $column['type_name'] === 'time' => '08:00:00',
                $column['type_name'] === 'longtext', $column['type_name'] === 'text' => '[]',
                in_array($column['type_name'], ['char', 'varchar'], true) => Str::random(min(20, (int) filter_var($column['type'], FILTER_SANITIZE_NUMBER_INT))),
                default => 1,
            };
        }

        return Schema::withoutForeignKeyConstraints(function () use ($table, $values) {
            if (isset($values['id'])) {
                DB::table($table)->insert($values);

                return (string) $values['id'];
            }

            return Schema::hasColumn($table, 'id')
                ? (string) DB::table($table)->insertGetId($values)
                : (string) DB::table($table)->insert($values);
        });
    }
}
