<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Services\PermissionRollout;
use Modules\User\Models\User;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * New permissions reach everyone who could do the work before, and removed ones can be put back.
 */
class PermissionRolloutTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private const OLD = 'human-resources.organization-list*users.view';

    private const NEW = 'human-resources.organization-list*users.export';

    private PermissionRollout $rollout;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rollout = app(PermissionRollout::class);
        $this->user = $this->createEmployee($this->createCompany());
        DB::table('permissions')->where('name', self::NEW)->delete();
    }

    public function test_a_new_permission_goes_to_the_roles_and_packages_of_the_old_one_and_never_to_a_person(): void
    {
        $this->grant($this->user, self::OLD);
        $other = $this->createEmployee($this->createCompany());
        $this->grant($other, 'settings.roles*roles.list');
        $packageId = $this->package(self::OLD);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $this->id(self::OLD), 'model_type' => User::class,
            'model_uuid' => (string) $other->id, 'company_id' => (string) Str::uuid(),
        ]);

        $given = $this->rollout->add(['ORGANIZATION_USERS_EXPORT' => ['ORGANIZATION_USERS_VIEW']]);

        $this->assertContains((string) $other->id, $this->holders(self::OLD)['users']);
        $this->assertSame([...$this->holders(self::OLD), 'users' => []], $this->holders(self::NEW));
        $this->assertContains($packageId, $this->holders(self::NEW)['packages']);
        $this->assertGreaterThan(0, $given['ORGANIZATION_USERS_EXPORT']['role_has_permissions']);
        $this->assertSame('ORGANIZATION_USERS_EXPORT', DB::table('permissions')->where('name', self::NEW)->value('key'));
        tenancy()->initialize(Company::query()->find($this->user->company_id));
        setPermissionsTeamId($this->user->company_id);
        $this->assertTrue($this->user->fresh()->hasPermissionTo(self::NEW, 'api'));
    }

    public function test_adding_twice_changes_nothing(): void
    {
        $this->grant($this->user, self::OLD);
        $this->rollout->add(['ORGANIZATION_USERS_EXPORT' => ['ORGANIZATION_USERS_VIEW']]);
        $before = $this->holders(self::NEW);

        $again = $this->rollout->add(['ORGANIZATION_USERS_EXPORT' => ['ORGANIZATION_USERS_VIEW']]);

        $this->assertSame([0, 0], array_values($again['ORGANIZATION_USERS_EXPORT']));
        $this->assertSame($before, $this->holders(self::NEW));
    }

    public function test_an_unknown_key_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rollout->add(['NOT_A_PERMISSION' => ['ROLE_LIST']]);
    }

    public function test_a_removed_permission_comes_back_with_its_roles_and_packages(): void
    {
        $name = 'settings.old-screen*old-screen.list';
        $this->grant($this->user, $name, 'OLD_SCREEN_LIST');
        $packageId = $this->package($name, limit: 7);
        $holders = $this->holders($name);

        $this->assertSame(1, $this->rollout->remove([$name]));
        $this->assertDatabaseMissing('permissions', ['name' => $name]);

        $this->assertSame([$name], $this->rollout->restore([$name]));
        $this->assertSame($holders, $this->holders($name));
        $this->assertSame('OLD_SCREEN_LIST', DB::table('permissions')->where('name', $name)->value('key'));
        $this->assertSame(7, DB::table('package_permission')->where(['package_id' => $packageId, 'permission_id' => $this->id($name)])->value('limit'));
        $this->assertSame([], $this->rollout->restore([$name]), 'It can be put back once.');
    }

    public function test_a_role_deleted_in_between_does_not_stop_the_restore(): void
    {
        $name = 'settings.old-screen*old-screen.list';
        $this->grant($this->user, $name);
        $this->rollout->remove([$name]);
        DB::table('roles')->where('company_id', $this->user->company_id)->delete();

        $this->artisan('permissions:restore', ['names' => [$name]])->assertExitCode(0);

        $this->assertDatabaseHas('permissions', ['name' => $name]);
        $this->assertSame([], $this->holders($name)['roles']);
    }

    public function test_a_permission_still_in_the_config_cannot_be_removed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rollout->remove([self::OLD]);
    }

    public function test_every_project_role_keeps_contractors_work_orders_and_safety(): void
    {
        DB::table('project_permissions')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'name' => 'project-management.project-management*role.view', 'submodule' => 'role', 'action' => 'view',
        ]);
        $roleId = (string) Str::uuid();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('project_roles')->insert($this->projectRole($roleId));

        $migration = require base_path('modules/Project/ProjectManagement/Database/Migrations/2027_01_01_170300_add_project_section_permissions.php');
        $migration->up();
        $migration->up();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $sections = DB::table('project_role_permissions')
            ->join('project_permissions', 'project_permissions.id', '=', 'project_permission_id')
            ->where('project_role_id', $roleId)->pluck('submodule')->countBy()->sortKeys()->all();
        $this->assertSame(['contractor' => 5, 'safety' => 6, 'work-order' => 6], $sections);
    }

    public function test_only_project_roles_that_see_notifications_receive_their_export(): void
    {
        $seesId = (string) Str::uuid();
        DB::table('project_permissions')->insertOrIgnore([
            'id' => $seesId, 'name' => config('projectmanagement.permissions.PROJECT_NOTIFICATION_LIST'), 'submodule' => 'notifications', 'action' => 'list',
        ]);
        $seesId = DB::table('project_permissions')->where('name', config('projectmanagement.permissions.PROJECT_NOTIFICATION_LIST'))->value('id');
        [$sees, $doesNot] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('project_roles')->insert([$this->projectRole($sees), $this->projectRole($doesNot)]);
        DB::table('project_role_permissions')->insert(['project_role_id' => $sees, 'project_permission_id' => $seesId]);

        (require base_path('modules/Project/ProjectManagement/Database/Migrations/2027_01_01_170300_add_project_section_permissions.php'))->up();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $exportId = DB::table('project_permissions')->where('name', config('projectmanagement.permissions.PROJECT_NOTIFICATION_EXPORT'))->value('id');
        $holders = DB::table('project_role_permissions')->where('project_permission_id', $exportId)->whereIn('project_role_id', [$sees, $doesNot])->pluck('project_role_id')->all();
        $this->assertSame([$sees], $holders);
    }

    public function test_only_project_roles_that_edit_notifications_receive_their_approval(): void
    {
        $name = config('projectmanagement.permissions.PROJECT_NOTIFICATION_UPDATE');
        DB::table('project_permissions')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'name' => $name, 'submodule' => 'notifications', 'action' => 'update',
        ]);
        [$edits, $doesNot] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('project_roles')->insert([$this->projectRole($edits), $this->projectRole($doesNot)]);
        DB::table('project_role_permissions')->insert([
            'project_role_id' => $edits, 'project_permission_id' => DB::table('project_permissions')->where('name', $name)->value('id'),
        ]);

        $migration = require base_path('modules/Project/ProjectManagement/Database/Migrations/2027_01_02_020000_give_notification_approval_to_editors.php');
        $migration->up();
        $migration->up();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        foreach (['PROJECT_NOTIFICATION_APPROVE', 'PROJECT_NOTIFICATION_REJECT'] as $key) {
            $holders = DB::table('project_role_permissions')
                ->join('project_permissions', 'project_permissions.id', '=', 'project_permission_id')
                ->where('project_permissions.name', config("projectmanagement.permissions.{$key}"))
                ->whereIn('project_role_id', [$edits, $doesNot])->pluck('project_role_id')->all();
            $this->assertSame([$edits], $holders, $key);
        }
    }

    private function package(string $permission, ?int $limit = null): string
    {
        $id = (string) Str::uuid();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('packages')->insert($this->requiredColumns('packages', ['id' => $id]));
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        DB::table('package_permission')->insert(['package_id' => $id, 'permission_id' => $this->id($permission), 'limit' => $limit]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function projectRole(string $id): array
    {
        return $this->requiredColumns('project_roles', ['id' => $id]);
    }

    /**
     * A value for every column that has no default.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function requiredColumns(string $table, array $values): array
    {
        foreach (DB::select("SHOW COLUMNS FROM {$table}") as $column) {
            if ($column->Null === 'NO' && $column->Default === null && ! isset($values[$column->Field])) {
                $values[$column->Field] = match (true) {
                    str_contains($column->Type, 'json'), str_contains($column->Type, 'longtext') => '{"ar":"x"}',
                    str_contains($column->Type, 'char(36)') => (string) Str::uuid(),
                    str_contains($column->Type, 'int'), str_contains($column->Type, 'decimal') => 1,
                    default => Str::random(6),
                };
            }
        }

        return $values;
    }

    private function id(string $name): string
    {
        return DB::table('permissions')->where('name', $name)->value('id')
            ?? tap((string) Str::uuid(), fn (string $id) => DB::table('permissions')->insert(['id' => $id, 'name' => $name, 'guard_name' => 'api', 'status' => 1]));
    }

    /** @return array<string, list<string>> */
    private function holders(string $name): array
    {
        $id = $this->id($name);

        return [
            'roles' => DB::table('role_has_permissions')->where('permission_id', $id)->orderBy('role_id')->pluck('role_id')->all(),
            'packages' => DB::table('package_permission')->where('permission_id', $id)->orderBy('package_id')->pluck('package_id')->all(),
            'users' => DB::table('model_has_permissions')->where('permission_id', $id)->orderBy('model_uuid')->pluck('model_uuid')->all(),
        ];
    }
}
