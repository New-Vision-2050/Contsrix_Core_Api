<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/** The support manager field in the forms that add a company, a client or a broker. */
class SupportManagersTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        DB::table('companies')->where('id', $this->company->id)->update(['is_central_company' => 1]);
        $this->user = $this->createEmployee($this->company->fresh());
    }

    public function test_who_adds_a_company_gets_names_only(): void
    {
        $this->grant($this->user, Permission::COMPANY_CREATE(), 'COMPANY_CREATE');

        $rows = $this->supportManagers()->assertOk()->json('payload');

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame(['id', 'name'], array_keys($row));
        }
    }

    public function test_the_users_screen_keeps_the_whole_record(): void
    {
        $this->grant($this->user, Permission::USER_LIST(), 'USER_LIST');

        $rows = $this->supportManagers()->assertOk()->json('payload');

        $this->assertNotEmpty($rows);
        $this->assertArrayHasKey('email', $rows[0]);
    }

    public function test_who_adds_clients_in_their_own_table_gets_through(): void
    {
        $this->table('clients-table', 2);
        $this->grant($this->user, 'crm.Clients*1.create', 'DYNAMIC.clients-table_CREATE');

        $this->supportManagers()->assertOk();
    }

    public function test_who_adds_employees_in_their_own_table_is_refused(): void
    {
        $this->table('employees-table', 1);
        $this->grant($this->user, 'hr.Employees*1.create', 'DYNAMIC.employees-table_CREATE');

        $this->assertSame(self::REFUSAL, $this->supportManagers()->json('error'));
    }

    public function test_who_only_sees_companies_is_refused(): void
    {
        $this->grant($this->user, Permission::COMPANY_LIST(), 'COMPANY_LIST');

        $this->assertSame(self::REFUSAL, $this->supportManagers()->json('error'));
    }

    private function supportManagers(): TestResponse
    {
        return $this->actingAs($this->user->fresh(), 'api')
            ->withHeaders(['X-Tenant' => (string) $this->company->id, 'Accept' => 'application/json'])
            ->getJson('/api/v1/users/admin-users');
    }

    private function table(string $slug, int $role): void
    {
        $formId = (string) Str::uuid();
        DB::table('registration_forms')->insert([
            'id' => $formId, 'name' => json_encode(['en' => $slug]), 'slug' => $slug.'-form',
            'company_user_role_map' => $role, 'is_active' => 1,
        ]);
        $programId = (string) Str::uuid();
        DB::table('programs')->insert(['id' => $programId, 'name' => json_encode(['en' => $slug]), 'slug' => $slug.'-program']);
        DB::table('sub_entities')->insert([
            'id' => (string) Str::uuid(), 'super_entity' => (string) Str::uuid(), 'name' => json_encode(['en' => $slug]),
            'slug' => $slug, 'icon' => 'users', 'main_program_id' => $programId, 'is_active' => 1, 'is_registrable' => 1,
            'default_attributes' => '[]', 'registration_form_id' => $formId,
        ]);
    }
}
