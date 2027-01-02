<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\RoleAndPermission\Enums\Permission;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * What the role dialog gets: every permission of the company, named, and which ones the role holds.
 */
class RoleScreenPermissionsTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    public function test_the_role_dialog_shows_every_kind_of_permission_with_its_name(): void
    {
        $company = $this->createCompany();
        DB::table('companies')->where('id', $company->id)->update(['is_central_company' => 1]);
        $user = $this->createEmployee($company->fresh());
        $this->grant($user, Permission::ROLE_VIEW(), 'ROLE_VIEW');
        $this->grant($user, Permission::EMPLOYEE_TASK_APPROVE(), 'EMPLOYEE_TASK_APPROVE');
        $roleId = DB::table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_id')->where('company_id', $company->id)
            ->where('permission_id', DB::table('permissions')->where('name', Permission::EMPLOYEE_TASK_APPROVE())->value('id'))
            ->value('role_id');

        $response = $this->actingAs($user->fresh(), 'api')
            ->withHeaders(['X-Tenant' => (string) $company->id, 'Accept' => 'application/json', 'Lang' => 'ar', 'Accept-Language' => 'ar'])
            ->getJson("/api/v1/role_and_permissions/roles/{$roleId}");

        $response->assertOk();
        $tasks = collect($response->json('payload.permissions')['مهام الموظفين']['المهام']['المهام'])->keyBy('type');
        $this->assertSame('اعتماد', $tasks['approve']['type_name']);
        $this->assertSame('اعتماد المهام', $tasks['approve']['name']);
        $this->assertTrue($tasks['approve']['is_active']);
        $this->assertFalse($tasks['reject']['is_active']);
    }

    /** The central company picks from all the permissions, the others from those of their package. */
    public function test_the_central_company_gets_all_the_permissions_to_choose_from(): void
    {
        $user = $this->createEmployee($this->createCentralCompany());
        $this->grant($user, Permission::ROLE_CREATE(), 'ROLE_CREATE');

        $response = $this->actingAs($user->fresh(), 'api')
            ->withHeaders(['X-Tenant' => (string) $user->company_id, 'Accept' => 'application/json', 'Lang' => 'ar', 'Accept-Language' => 'ar'])
            ->getJson('/api/v1/role_and_permissions/permissions/lookup');

        $response->assertOk();
        $tasks = collect($response->json('payload')['مهام الموظفين']['المهام']['المهام'])->pluck('name', 'type');
        $this->assertSame('اعتماد المهام', $tasks['approve']);
    }
}
