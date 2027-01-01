<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * What `permission:a|b|c` on a route lets through. The route here is made for the test; it goes through the
 * same middleware as every real one.
 */
class PermissionMiddlewareTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private const LIST = 'perm-test.lookups*item.list';

    private const VIEW = 'perm-test.lookups*item.view';

    private const UPDATE = 'perm-test.lookups*item.update';

    private const OTHER = 'perm-test.other*thing.view';

    private const ROUTE = '/api/v1/__perm-test/any';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:api', 'permission:'.implode('|', [self::LIST, self::VIEW, self::UPDATE])])
            ->get(self::ROUTE, fn () => response()->json(['ok' => true]));

        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
    }

    /** @return array<string, array{string}> */
    public static function listedPermissions(): array
    {
        return ['list' => [self::LIST], 'view' => [self::VIEW], 'update' => [self::UPDATE]];
    }

    public function test_a_user_with_none_of_the_listed_permissions_is_refused(): void
    {
        $this->grant($this->user, self::OTHER, 'OTHER_VIEW');

        $this->open()->assertNotFound()->assertJsonPath('success', false);
    }

    public function test_a_user_with_no_permission_at_all_is_refused(): void
    {
        $this->open()->assertNotFound();
    }

    #[DataProvider('listedPermissions')]
    public function test_any_one_of_the_listed_permissions_opens_the_route(string $name): void
    {
        $this->grant($this->user, $name, 'KEY_'.Str::upper(Str::random(5)));

        $this->open()->assertOk()->assertJson(['ok' => true]);
    }

    public function test_the_refusal_is_a_404_and_not_a_403_because_the_web_app_signs_out_on_401_and_403(): void
    {
        $this->assertSame(404, $this->open()->getStatusCode());
    }

    public function test_a_permission_that_is_switched_off_opens_nothing(): void
    {
        $this->grant($this->user, self::VIEW, 'VIEW_KEY');
        DB::table('permissions')->where('name', self::VIEW)->update(['status' => 0]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->open()->assertNotFound();
    }

    public function test_a_switched_off_permission_does_not_block_another_listed_permission(): void
    {
        $this->grant($this->user, self::VIEW, 'VIEW_KEY');
        $this->grant($this->user, self::LIST, 'LIST_KEY');
        DB::table('permissions')->where('name', self::VIEW)->update(['status' => 0]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->open()->assertOk();
    }

    public function test_a_listed_name_that_no_permission_row_has_does_not_block_the_others(): void
    {
        // Only UPDATE exists as a row: LIST and VIEW are names the database never heard of.
        $this->grant($this->user, self::UPDATE, 'UPDATE_KEY');

        $this->open()->assertOk();
    }

    public function test_a_role_of_another_company_grants_nothing(): void
    {
        $this->grant($this->user, self::VIEW, 'VIEW_KEY');

        // The same role assignment, recorded under another company.
        DB::table('model_has_roles')->where('model_uuid', (string) $this->user->id)->update(['company_id' => (string) Str::uuid()]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->open()->assertNotFound();
    }

    public function test_an_employee_of_another_company_does_not_get_the_permission_of_this_one(): void
    {
        $other = $this->createCompany();
        $colleague = $this->createEmployee($other);
        $this->grant($colleague, self::VIEW, 'VIEW_KEY');

        tenancy()->initialize($this->company);
        $this->open()->assertNotFound();
    }

    public function test_the_super_admin_of_the_central_company_gets_through(): void
    {
        $this->makeSuperAdmin($this->user, central: true);

        $this->open()->assertOk();
    }

    public function test_a_super_admin_role_in_an_ordinary_company_gets_nothing_for_free(): void
    {
        $this->makeSuperAdmin($this->user, central: false);

        $this->open()->assertNotFound();
    }

    private function open(): TestResponse
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->actingAs($this->user->fresh(), 'api')
            ->withHeaders(['X-Tenant' => (string) $this->user->company_id])
            ->getJson(self::ROUTE);
    }

    private function makeSuperAdmin(User $user, bool $central): void
    {
        $roleId = (string) Str::uuid();
        DB::table('roles')->insert(['id' => $roleId, 'company_id' => $user->company_id, 'name' => 'super-admin', 'guard_name' => 'api', 'status' => 1]);
        DB::table('model_has_roles')->insert([
            'role_id' => $roleId, 'model_type' => User::class, 'model_uuid' => (string) $user->id, 'company_id' => $user->company_id,
        ]);
        DB::table('companies')->where('id', $user->company_id)->update(['is_central_company' => $central ? 1 : 0]);

        tenancy()->end();
        tenancy()->initialize(Company::query()->findOrFail($user->company_id));
    }
}
