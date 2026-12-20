<?php

declare(strict_types=1);

namespace Tests\Feature\Performance;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Country\Models\Country;
use Modules\User\Models\User;
use Tests\TestCase;

/**
 * The user lists must cost a fixed number of queries, not several per user.
 * Production GET /users ran 5,380 queries for ~1,000 employees.
 */
class UserListQueryCountTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    private User $actor;

    private string $roleId;

    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('company_users_companies') || ! Schema::hasTable('management_hierarchies')) {
            $this->markTestSkipped('Database tables missing.');
        }

        $country = Country::query()->first()
            ?? Country::query()->create(['name' => 'Test Country', 'phonecode' => '20', 'status' => 1]);

        $this->company = Company::withoutEvents(fn () => Company::query()->create([
            'id' => (string) Str::uuid(),
            'name' => ['en' => 'Query Count Company'],
            'user_name' => 'query_count_'.Str::random(6),
            'email' => 'query-count-'.Str::random(6).'@example.test',
            'phone' => '01000000000',
            'country_id' => $country->id,
            'company_type_id' => (string) Str::uuid(),
            'company_field_id' => (string) Str::uuid(),
            'registration_type_id' => (string) Str::uuid(),
            'general_manager_id' => (string) Str::uuid(),
            'is_active' => 1,
            'complete_data' => 1,
            'serial_no' => 'QC-'.Str::upper(Str::random(8)),
        ]));
        tenancy()->initialize($this->company);

        $this->roleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'id' => $this->roleId,
            'company_id' => $this->company->id,
            'name' => 'qc-role-'.Str::random(6),
            'guard_name' => 'api',
            'status' => 1,
        ]);

        $this->branchId = (int) DB::table('management_hierarchies')->insertGetId([
            'name' => 'QC Branch',
            'company_id' => $this->company->id,
            'type' => 'branch',
        ]);

        $this->actor = $this->createEmployee();
    }

    public function test_users_list_query_count_does_not_grow_with_users(): void
    {
        $this->createEmployees(3);
        $few = $this->countQueries('/api/v1/users');

        $this->createEmployees(15);
        $many = $this->countQueries('/api/v1/users');

        $this->assertSame($few, $many, "GET /users ran {$few} queries for 4 users and {$many} for 19.");
    }

    public function test_employees_list_query_count_does_not_grow_with_users(): void
    {
        $this->createEmployees(3);
        $few = $this->countQueries('/api/v1/company-users/employees?per_page=100');

        $this->createEmployees(15);
        $many = $this->countQueries('/api/v1/company-users/employees?per_page=100');

        $this->assertSame($few, $many, "GET /company-users/employees ran {$few} queries for 4 users and {$many} for 19.");
    }

    private function countQueries(string $uri): int
    {
        // Warm-up request so boot-time and cached lookups are not counted.
        $this->actingAs($this->actor, 'api')->withHeader('X-Tenant', $this->company->id)->getJson($uri)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->actor, 'api')->withHeader('X-Tenant', $this->company->id)->getJson($uri)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function createEmployees(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->createEmployee();
        }
    }

    private function createEmployee(): User
    {
        $globalId = (string) Str::uuid();

        DB::table('company_users')->insert([
            'id' => (string) Str::uuid(),
            'global_id' => $globalId,
            'name' => 'Employee '.Str::random(4),
            'email' => Str::random(8).'@example.test',
        ]);

        $user = User::factory()->create([
            'company_id' => $this->company->id,
            'global_company_user_id' => $globalId,
            'management_hierarchy_id' => $this->branchId,
        ]);

        $cucId = (string) Str::uuid();
        DB::table('company_users_companies')->insert([
            'id' => $cucId,
            'company_id' => $this->company->id,
            'global_company_user_id' => $globalId,
            'role' => '1',
            'status' => '1',
        ]);

        DB::table('company_users_company_management_hierarchies')->insert([
            'id' => (string) Str::uuid(),
            'management_hierarchy_id' => $this->branchId,
            'company_user_company_id' => $cucId,
            'user_id' => (string) $user->id,
        ]);

        DB::table('model_has_roles')->insert([
            'role_id' => $this->roleId,
            'model_type' => User::class,
            'model_uuid' => (string) $user->id,
            'company_id' => $this->company->id,
        ]);

        return $user;
    }
}
