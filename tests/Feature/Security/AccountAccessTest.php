<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Exceptions\Handler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Auth\Enums\TokenAbility;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Country\Models\Country;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Who may open or change someone else's account.
 */
class AccountAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const NEW_PASSWORD = 'Changed#2027x';

    private Company $company;

    private Company $otherCompany;

    private User $actor;

    private User $colleague;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('company_users_companies') || ! Schema::hasTable('verfication_data')) {
            $this->markTestSkipped('Database tables missing.');
        }

        $this->company = $this->createCompany();
        $this->otherCompany = $this->createCompany();
        $this->actor = $this->createEmployee($this->company);
        $this->colleague = $this->createEmployee($this->company);
        $this->stranger = $this->createEmployee($this->otherCompany);
        tenancy()->initialize($this->company);
    }

    // ---- Reset password -------------------------------------------------------------------

    public function test_password_reset_needs_a_token(): void
    {
        $this->resetPassword($this->colleague, null)->assertUnprocessable();
        $this->resetPassword($this->colleague, 'made-up')->assertUnprocessable();

        $this->assertPasswordUnchanged($this->colleague);
    }

    public function test_password_reset_works_once_with_a_confirmed_code(): void
    {
        $token = $this->verificationToken($this->colleague, ['can_reset_password' => 1]);

        $this->resetPassword($this->colleague, $token)->assertSuccessful();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->colleague->fresh()->password));

        $this->resetPassword($this->colleague, $token)->assertUnprocessable();
    }

    public function test_password_reset_refuses_a_token_of_someone_else_or_of_another_flow(): void
    {
        foreach ([
            $this->verificationToken($this->actor, ['can_reset_password' => 1]),
            $this->verificationToken($this->colleague, ['can_reset_password' => 0]),
            $this->verificationToken($this->colleague, ['order' => 1]),
            $this->verificationToken($this->colleague, ['order' => 2]),
            $this->verificationToken($this->colleague, ['can_reset_password' => 1], now()->subMinute()),
        ] as $token) {
            $this->resetPassword($this->colleague, $token)->assertUnprocessable();
        }

        $this->assertPasswordUnchanged($this->colleague);
    }

    public function test_password_change_accepts_the_token_of_a_login_made_just_now(): void
    {
        $this->resetPassword($this->colleague, $this->accessToken($this->colleague, ['auth_time' => time()]))
            ->assertSuccessful();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $this->colleague->fresh()->password));
    }

    public function test_password_change_refuses_other_access_tokens(): void
    {
        foreach ([
            $this->accessToken($this->colleague, []),
            $this->accessToken($this->colleague, ['auth_time' => time() - 3600]),
            $this->accessToken($this->actor, ['auth_time' => time()]),
        ] as $token) {
            $this->resetPassword($this->colleague, $token)->assertUnprocessable();
        }

        $this->assertPasswordUnchanged($this->colleague);
    }

    public function test_password_change_accepts_the_next_login_step_of_the_signed_in_user(): void
    {
        $token = $this->verificationToken($this->colleague, ['order' => 2]);

        $this->as($this->colleague);
        $this->resetPassword($this->colleague, $token)->assertSuccessful();
    }

    // ---- Login as admin -------------------------------------------------------------------

    public function test_login_as_admin_accepts_only_its_own_token(): void
    {
        foreach ([['order' => 1], ['can_reset_password' => 1], ['change_email' => 1]] as $data) {
            $response = $this->postJson('/api/v1/auths/login-as-admin', [
                'token' => $this->verificationToken($this->colleague, $data),
            ], $this->tenantHeader());

            $this->assertFalse($response->isSuccessful());
            $this->assertNull($response->json('payload.token'));
        }

        $this->postJson('/api/v1/auths/login-as-admin', [
            'token' => $this->verificationToken($this->colleague, ['login_as_admin' => 1]),
        ], $this->tenantHeader())->assertOk();
    }

    public function test_only_the_central_company_can_open_another_company(): void
    {
        $uri = '/api/v1/auths/get-data-for-login-as-admin?company_id='.$this->otherCompany->id;

        $this->as($this->actor)->getJson($uri)->assertNotFound();

        $this->grant($this->actor, Permission::COMPANY_VIEW());
        $this->as($this->actor)->getJson($uri)->assertForbidden();

        $this->assertSame(0, DB::table('verfication_data')->count());
    }

    // ---- One-time code in the profile ------------------------------------------------------

    public function test_profile_shows_the_last_code_only_to_someone_who_can_edit_employees(): void
    {
        DB::table('otps')->insert([
            'identifier' => $this->colleague->email, 'token' => '918273', 'validity' => 10, 'valid' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $uri = '/api/v1/company-users/profile/'.$this->colleague->id;

        $response = $this->as($this->actor)->getJson($uri)->assertOk();
        $this->assertNull($response->json('payload.last_otp'));
        $this->assertStringNotContainsString('918273', $response->getContent());

        $this->grant($this->actor, Permission::USER_UPDATE());
        $this->assertSame('918273', (string) $this->as($this->actor)->getJson($uri)->assertOk()->json('payload.last_otp'));
    }

    // ---- Company of the request ------------------------------------------------------------

    public function test_the_url_cannot_choose_another_company(): void
    {
        $this->grant($this->actor, Permission::USER_LIST());
        tenancy()->end();

        $ids = collect($this->actingAs($this->actor, 'api')
            ->getJson('/api/v1/company-users/employees?per_page=100&tenant='.$this->otherCompany->id)
            ->assertOk()->json('payload'))->pluck('id');

        $this->assertSame((string) $this->company->id, (string) tenant('id'));
        $this->assertNotContains((string) $this->stranger->id, $ids->all());
    }

    // ---- Employees -------------------------------------------------------------------------

    public function test_employee_writes_need_a_permission(): void
    {
        $this->as($this->actor)->postJson('/api/v1/company-users/employees', [])->assertNotFound();
        $this->as($this->actor)->postJson('/api/v1/company-users/employees/'.$this->colleague->id, [])->assertNotFound();
        $this->as($this->actor)->patchJson($this->statusUri($this->colleague), ['status' => 0])->assertNotFound();
        $this->assertSame('1', $this->employeeStatus($this->colleague));

        $this->grant($this->actor, Permission::USER_CREATE());
        $this->as($this->actor)->postJson('/api/v1/company-users/employees', [])->assertUnprocessable();
    }

    public function test_employee_writes_accept_the_permission_of_the_employees_section(): void
    {
        $this->grant($this->actor, 'hr.employees*x.create', $this->employeesSectionKey('CREATE'));

        $this->as($this->actor)->postJson('/api/v1/company-users/employees', [])->assertUnprocessable();
        $this->as($this->actor)->patchJson($this->statusUri($this->colleague), ['status' => 0])->assertNotFound();
    }

    public function test_employee_status_changes_inside_the_company_only(): void
    {
        $this->grant($this->actor, Permission::USER_UPDATE());

        $this->as($this->actor)->patchJson($this->statusUri($this->stranger), ['status' => 0])->assertNotFound();
        $this->assertSame('1', $this->employeeStatus($this->stranger));

        $this->as($this->actor)->patchJson($this->statusUri($this->colleague), ['status' => 0])->assertSuccessful();
        $this->assertSame('0', $this->employeeStatus($this->colleague));
    }

    public function test_the_clients_and_brokers_screens_do_not_reach_an_employee(): void
    {
        foreach (['clients', 'brokers'] as $screen) {
            $this->as($this->actor)
                ->patchJson("/api/v1/company-users/{$screen}/{$this->colleague->id}/status", ['status' => 0])
                ->assertNotFound();
        }

        $this->assertSame('1', $this->employeeStatus($this->colleague));
    }

    // ---- Errors ----------------------------------------------------------------------------

    public function test_errors_do_not_print_the_stack_trace(): void
    {
        foreach ([new \RuntimeException('x'), new NotFoundHttpException('x')] as $e) {
            $this->assertArrayNotHasKey('trace', Handler::handle($e)->getData(true));
        }
    }

    // ---- Helpers ---------------------------------------------------------------------------

    private function as(User $user): static
    {
        return $this->actingAs($user, 'api')->withHeaders($this->tenantHeader());
    }

    /** @return array<string, string> */
    private function tenantHeader(): array
    {
        return ['X-Tenant' => (string) $this->company->id];
    }

    private function resetPassword(User $user, ?string $token): TestResponse
    {
        return $this->postJson('/api/v1/auths/reset-password', [
            'identifier' => $user->email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
            'token' => $token,
        ], $this->tenantHeader());
    }

    private function assertPasswordUnchanged(User $user): void
    {
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    /** @param array<string, mixed> $data */
    private function verificationToken(User $user, array $data, ?\DateTimeInterface $expiresAt = null): string
    {
        $token = Str::random(40);
        DB::table('verfication_data')->insert([
            'id' => (string) Str::uuid(),
            'token' => $token,
            'user_id' => (string) $user->id,
            'data' => json_encode($data),
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
        ]);

        return $token;
    }

    /** @param array<string, mixed> $claims */
    private function accessToken(User $user, array $claims): string
    {
        return JWTAuth::claims(['token_ability' => TokenAbility::ACCESS_API->value] + $claims + ['auth_time' => 0])->fromUser($user);
    }

    private function grant(User $user, string $permission, ?string $key = null): void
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

    /** A sidebar section that uses the employee form, and the key of its permission. */
    private function employeesSectionKey(string $action): string
    {
        $formId = (string) Str::uuid();
        DB::table('registration_forms')->insert([
            'id' => $formId, 'name' => json_encode(['en' => 'Employees']), 'slug' => 'employees-'.Str::random(5),
            'company_user_role_map' => 1, 'is_active' => 1,
        ]);
        $programId = (string) Str::uuid();
        DB::table('programs')->insert(['id' => $programId, 'name' => json_encode(['en' => 'HR']), 'slug' => 'hr-'.Str::random(5)]);
        $slug = 'employees-'.Str::lower(Str::random(6));
        DB::table('sub_entities')->insert([
            'id' => (string) Str::uuid(), 'super_entity' => (string) Str::uuid(), 'name' => json_encode(['en' => 'Employees']),
            'slug' => $slug, 'icon' => 'users', 'main_program_id' => $programId, 'is_active' => 1, 'is_registrable' => 1,
            'default_attributes' => '[]', 'registration_form_id' => $formId,
        ]);

        return "DYNAMIC.{$slug}_{$action}";
    }

    private function statusUri(User $user): string
    {
        return "/api/v1/company-users/employees/{$user->id}/status";
    }

    private function employeeStatus(User $user): string
    {
        return (string) DB::table('company_users_companies')
            ->where('global_company_user_id', $user->global_company_user_id)->where('role', '1')->value('status');
    }

    private function createCompany(): Company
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

    private function createEmployee(Company $company): User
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
