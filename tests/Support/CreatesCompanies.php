<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Country\Models\Country;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * Companies, employees and permissions for feature tests.
 */
trait CreatesCompanies
{
    protected function grant(User $user, string $permission, ?string $key = null): void
    {
        $roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'id' => $roleId, 'company_id' => $user->company_id, 'name' => 'role-'.Str::random(6),
            'guard_name' => 'api', 'status' => 1,
        ]);
        $permissionId = DB::table('permissions')->where('name', $permission)->value('id');
        if ($permissionId === null) {
            $permissionId = (string) Str::uuid();
            DB::table('permissions')->insert([
                'id' => $permissionId, 'name' => $permission, 'key' => $key, 'guard_name' => 'api', 'status' => 1,
            ]);
        }
        DB::table('permissions')->where('id', $permissionId)->update(['status' => 1]);
        DB::table('role_has_permissions')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
        DB::table('model_has_roles')->insert([
            'role_id' => $roleId, 'model_type' => User::class, 'model_uuid' => (string) $user->id,
            'company_id' => $user->company_id,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    protected function createCompany(): Company
    {
        $country = Country::query()->first()
            ?? Country::query()->create(['name' => 'Test Country', 'phonecode' => '20', 'status' => 1]);

        $company = Company::withoutEvents(fn () => Company::query()->create([
            'id' => (string) Str::uuid(),
            'name' => ['en' => 'Access Company'],
            'user_name' => 'access_'.Str::random(6),
            'email' => 'access-'.Str::random(6).'@example.test',
            'phone' => '01000000000',
            'country_id' => $country->id,
            'company_type_id' => (string) Str::uuid(),
            'company_field_id' => (string) Str::uuid(),
            'registration_type_id' => (string) Str::uuid(),
            'general_manager_id' => (string) Str::uuid(),
            'is_active' => 1,
            'complete_data' => 1,
            'serial_no' => 'AC-'.Str::upper(Str::random(8)),
        ]));

        foreach (['email', 'phone'] as $key) {
            DB::table('identifier_settings')->insert([
                'id' => (string) Str::uuid(), 'key' => $key, 'status' => 1, 'company_id' => $company->id,
            ]);
        }
        DB::table('drivers')->insert([
            'id' => (string) Str::uuid(), 'driver_type' => 'sms', 'name' => 'mora', 'company_id' => $company->id,
            'config' => json_encode(['SMS_MORA_KEY' => '', 'SMS_MORA_USER' => '', 'SMS_MORA_SENDER' => '']),
        ]);

        return $company;
    }

    /** The company that runs the system. Some permissions count only there. */
    protected function createCentralCompany(): Company
    {
        $company = $this->createCompany();
        DB::table('companies')->where('id', $company->id)->update(['is_central_company' => 1]);

        return $company->refresh();
    }

    protected function createEmployee(Company $company): User
    {
        tenancy()->initialize($company);
        $globalId = (string) Str::uuid();
        $email = Str::lower(Str::random(8)).'@example.test';
        $branchId = DB::table('management_hierarchies')->insertGetId([
            'name' => 'Branch', 'company_id' => $company->id, 'type' => 'branch',
        ]);
        DB::table('company_users')->insert([
            'id' => $globalId, 'global_id' => $globalId, 'name' => 'Employee '.Str::random(4), 'email' => $email,
        ]);
        $user = User::factory()->create([
            'company_id' => $company->id, 'global_company_user_id' => $globalId, 'email' => $email,
            'management_hierarchy_id' => $branchId,
        ]);
        DB::table('company_users_companies')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $company->id, 'global_company_user_id' => $globalId,
            'role' => '1', 'status' => '1',
        ]);

        return $user;
    }
}
