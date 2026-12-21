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

    public function test_users_list_prints_each_roles_permission_count(): void
    {
        foreach (range(1, 3) as $i) {
            $permissionId = (string) Str::uuid();
            DB::table('permissions')->insert([
                'id' => $permissionId,
                'name' => 'qc-permission-'.$i.'-'.Str::random(6),
                'guard_name' => 'api',
                'status' => 1,
                'company_id' => $this->company->id,
            ]);
            DB::table('role_has_permissions')->insert([
                'permission_id' => $permissionId,
                'role_id' => $this->roleId,
            ]);
        }
        $this->createEmployees(2);

        // A second role with one permission, given to one user next to the first role.
        $otherRoleId = (string) Str::uuid();
        DB::table('roles')->insert([
            'id' => $otherRoleId,
            'company_id' => $this->company->id,
            'name' => 'qc-role-'.Str::random(6),
            'guard_name' => 'api',
            'status' => 1,
        ]);
        $permissionId = (string) Str::uuid();
        DB::table('permissions')->insert([
            'id' => $permissionId,
            'name' => 'qc-permission-other-'.Str::random(6),
            'guard_name' => 'api',
            'status' => 1,
            'company_id' => $this->company->id,
        ]);
        DB::table('role_has_permissions')->insert(['permission_id' => $permissionId, 'role_id' => $otherRoleId]);
        DB::table('model_has_roles')->insert([
            'role_id' => $otherRoleId,
            'model_type' => User::class,
            'model_uuid' => (string) $this->actor->id,
            'company_id' => $this->company->id,
        ]);

        $users = $this->actingAs($this->actor, 'api')
            ->withHeader('X-Tenant', $this->company->id)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->json('payload');

        $counts = collect($users)
            ->flatMap(fn ($user) => $user['roles'])
            ->mapWithKeys(fn ($role) => [$role['id'] => $role['permission_count']])
            ->all();
        $this->assertEquals([$this->roleId => 3, $otherRoleId => 1], $counts);
    }

    public function test_api_request_log_is_written_after_the_response(): void
    {
        DB::table('api_request_logs')->delete();

        $this->actingAs($this->actor, 'api')
            ->withHeader('X-Tenant', $this->company->id)
            ->getJson('/api/v1/users')
            ->assertOk();

        $log = DB::table('api_request_logs')->where('path', 'api/v1/users')->first();
        $this->assertNotNull($log, 'LogApiRequestMiddleware::terminate() should still store the request.');
        $this->assertSame(200, (int) $log->response_status);
        $this->assertGreaterThan(0, (int) $log->duration_ms);
        $this->assertStringContainsString('"code"', (string) $log->response_body);
    }

    public function test_employees_list_query_count_does_not_grow_with_users(): void
    {
        $this->createEmployees(3);
        $few = $this->countQueries('/api/v1/company-users/employees?per_page=100');

        $this->createEmployees(15);
        $many = $this->countQueries('/api/v1/company-users/employees?per_page=100');

        $this->assertSame($few, $many, "GET /company-users/employees ran {$few} queries for 4 users and {$many} for 19.");
    }

    public function test_employee_records_list_query_count_does_not_grow_with_users(): void
    {
        $registrationFormId = (string) Str::uuid();
        DB::table('registration_forms')->insert([
            'id' => $registrationFormId,
            'name' => json_encode(['en' => 'Employees']),
            'slug' => 'employees-'.Str::random(5),
            'company_user_role_map' => 1,
            'is_active' => 1,
        ]);
        $programId = (string) Str::uuid();
        DB::table('programs')->insert([
            'id' => $programId,
            'name' => json_encode(['en' => 'HR']),
            'slug' => 'hr-'.Str::random(5),
        ]);
        $subEntityId = (string) Str::uuid();
        DB::table('sub_entities')->insert([
            'id' => $subEntityId,
            'super_entity' => (string) Str::uuid(),
            'name' => json_encode(['en' => 'Employees']),
            'icon' => 'users',
            'main_program_id' => $programId,
            'is_active' => 1,
            'is_registrable' => 1,
            'default_attributes' => '[]',
            'registration_form_id' => $registrationFormId,
        ]);
        DB::table('drivers')->insert([
            'id' => (string) Str::uuid(),
            'driver_type' => 'sms',
            'name' => 'mora',
            'config' => json_encode(['SMS_MORA_KEY' => '', 'SMS_MORA_USER' => '', 'SMS_MORA_SENDER' => '']),
            'company_id' => $this->company->id,
        ]);
        $uri = "/api/v1/sub_entities/records/list?sub_entity_id={$subEntityId}&registration_form_id={$registrationFormId}&per_page=50";

        $this->createEmployees(3);
        DB::table('company_users_companies')->update(['sub_entity_id' => $subEntityId]);
        $few = $this->countQueries($uri);

        $this->createEmployees(15);
        DB::table('company_users_companies')->update(['sub_entity_id' => $subEntityId]);
        $many = $this->countQueries($uri);

        $this->assertSame($few, $many, "GET /sub_entities/records/list ran {$few} queries for 4 employees and {$many} for 19.");

        // Payload stays lean: no sibling job title lists, no relations on company users.
        $response = $this->actingAs($this->actor, 'api')->withHeader('X-Tenant', $this->company->id)
            ->getJson($uri)->assertOk();
        $rows = $response->json('payload');

        // Each step of the request is timed in Server-Timing.
        foreach (['load', 'load-count', 'load-page', 'load-relations', 'present', 'attendance', 'json'] as $step) {
            $this->assertStringContainsString($step.';dur=', (string) $response->headers->get('Server-Timing'));
        }
        $row = collect($rows)->first(fn ($r) => ! empty($r['user_professional_data']['job_title']));
        $this->assertNotNull($row);
        $this->assertArrayHasKey('job_type', $row['user_professional_data']['job_title']);
        $this->assertArrayNotHasKey('job_titles', $row['user_professional_data']['job_title']['job_type']);
        $this->assertArrayNotHasKey('job_titles', $row['user_professional_data']['job_type']);
        $this->assertSame('Office hours', $row['user_professional_data']['attendance_constraint']['constraint_name']);
        $this->assertSame('primary', $row['attendance_constraints'][0]['type']);
        // Branch user count and tree counts are filled in bulk, same values as before.
        $branch = $row['user_professional_data']['branch'];
        $this->assertSame(DB::table('user_professional_datas')->where('branch_id', $this->branchId)->count(), $branch['user_count']);
        $this->assertArrayHasKey('department_count', $branch);
        $this->assertSame($row['image_url'], $row['photo']);
        $this->assertNotEmpty($row['company']['users'][0]['id']);
        $this->assertArrayNotHasKey('user_professional_data', $row['company']['users'][0]);
        $this->assertArrayNotHasKey('company_user_companies', $row['companies'][0]['users'][0]);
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

        DB::table('user_professional_datas')->insert([
            'id' => (string) Str::uuid(),
            'company_id' => $this->company->id,
            'global_id' => $globalId,
            'user_id' => (string) $user->id,
            'branch_id' => $this->branchId,
            'management_id' => $this->branchId,
            'job_type_id' => $this->jobTypeId(),
            'job_title_id' => $this->jobTitleIds[$this->employeeCount++ % count($this->jobTitleIds)],
            'attendance_constraint_id' => $this->attendanceConstraintId($user),
        ]);

        return $user;
    }

    private ?string $attendanceConstraintId = null;

    /** Employees on a constraint: the presenters print it for every row. */
    private function attendanceConstraintId(User $creator): string
    {
        if ($this->attendanceConstraintId !== null) {
            return $this->attendanceConstraintId;
        }

        $this->attendanceConstraintId = (string) Str::uuid();
        DB::table('attendance_constraints')->insert([
            'id' => $this->attendanceConstraintId,
            'company_id' => $this->company->id,
            'constraint_type' => 'regular',
            'constraint_name' => 'Office hours',
            'created_by' => (string) $creator->id,
            'is_active' => 1,
            'inherit_from_parent' => 0,
            'priority' => 1,
        ]);

        return $this->attendanceConstraintId;
    }

    private ?string $jobTypeId = null;

    private array $jobTitleIds = [];

    private int $employeeCount = 0;

    /**
     * One job type with several titles: the presenters print a user count for the
     * type and for each of its titles, which used to run a COUNT per title per row.
     */
    private function jobTypeId(): string
    {
        if ($this->jobTypeId !== null) {
            return $this->jobTypeId;
        }

        $this->jobTypeId = (string) Str::uuid();
        DB::table('job_types')->insert([
            'id' => $this->jobTypeId,
            'company_id' => $this->company->id,
            'status' => 1,
        ]);
        foreach (range(1, 4) as $i) {
            $id = (string) Str::uuid();
            DB::table('job_titles')->insert([
                'id' => $id,
                'job_type_id' => $this->jobTypeId,
                'company_id' => $this->company->id,
                'status' => 1,
            ]);
            $this->jobTitleIds[] = $id;
        }

        return $this->jobTypeId;
    }
}
