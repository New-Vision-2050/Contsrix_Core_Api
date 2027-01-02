<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\ReadsRoutePermissions;
use Tests\Support\RecordsReachedRoutes;
use Tests\TestCase;

/**
 * No API opens just because someone is signed in: every route has a permission or a rule (docs/PERMISSIONS.md).
 */
class ApiAccessRulesTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use ReadsRoutePermissions;

    private const REFUSAL = 'User does not have the right permissions.';

    public function test_every_route_has_a_permission_or_a_rule(): void
    {
        $this->assertSame([], $this->audit()->run()['problems']['no_rule'], <<<'TEXT'
            These routes have no ->permission() and no rule, so everyone is refused.
            Add ->permission(Permission::KEY()) to the route, or a rule to Config/access.php of its module.
            TEXT);
    }

    public function test_every_rule_means_something(): void
    {
        $this->assertSame([], $this->audit()->run()['problems']['unknown_rule']);
    }

    public function test_no_rule_is_left_without_its_route_or_beside_a_permission(): void
    {
        $rules = app(ApiAccessRules::class);
        $routes = [];
        foreach ($this->audit()->apiRoutes() as $route) {
            $routes[$rules->label($route)] = $rules->hasOwnPermission($route);
        }

        $unused = array_filter(array_keys($rules->all()), fn (string $label) => $routes[$label] ?? true);

        $this->assertSame([], array_values($unused), 'Delete these rules: the route is gone, or has its own permission.');
    }

    /** What somebody with a login and Postman gets. */
    public function test_an_employee_without_permissions_is_refused_everywhere_else(): void
    {
        $user = $this->createEmployee($this->createCompany());
        $rules = app(ApiAccessRules::class);
        $tried = 0;
        $this->app->instance(ControllerDispatcher::class, $reached = new RecordsReachedRoutes);

        foreach ($this->audit()->apiRoutes() as $route) {
            $rule = $rules->for($route);
            if ($rule !== null && array_intersect($rule, ApiAccess::OPEN) !== []) {
                continue;
            }
            // These name a middleware that does not exist, so they answer 500 to everyone.
            if (in_array('tenant', $route->gatherMiddleware(), true)) {
                continue;
            }

            $path = preg_replace_callback('/\{\w+\??\}/', static fn () => (string) Str::uuid(), $route->uri());
            $this->send($user, $route->methods()[0], $path);
            $tried++;
        }

        $this->assertSame([], $reached->routes, 'These answer somebody who has no permission at all.');
        $this->assertGreaterThan(1000, $tried);
    }

    /** @return array<string, array{string, string, string}> method, path, permission key */
    public static function onePermissionEach(): array
    {
        return [
            'a key' => ['GET', 'admin/employee-tasks', 'EMPLOYEE_TASK_ADMIN_LIST'],
            'the employees of a picker, from a project' => ['GET', 'company-users/employees', 'PROJECT_MANAGEMENT_CREATE'],
            'the employees of a picker, from a leave policy' => ['GET', 'company-users/employees', 'LEAVE_POLICY_ASSIGN'],
            'branches and departments, from a client request' => ['GET', 'management_hierarchies/list?type=branch', 'CLIENT_REQUEST_CREATE'],
            'branches and departments, from the structure' => ['GET', 'management_hierarchies/list?type=department', 'ORGANIZATION_DEPARTMENT_VIEW'],
            'clients, from a project' => ['GET', 'company-users/clients', 'PROJECT_MANAGEMENT_CREATE'],
            'roles, from the attendance rules' => ['GET', 'role_and_permissions/roles', 'EMPLOYEE_ATTENDANCE_CONSTRAINTS_UPDATE'],
        ];
    }

    #[DataProvider('onePermissionEach')]
    public function test_one_permission_of_the_screen_opens_its_list(string $method, string $path, string $key): void
    {
        $user = $this->createEmployee($this->createCompany());
        DB::table('management_hierarchies')->where('id', $user->management_hierarchy_id)->update(['is_first_branch' => true]);
        $this->assertRefused($this->send($user, $method, $path));

        $this->grant($user, config("permissions.permissions.{$key}"), $key);

        $this->send($user, $method, $path)->assertSuccessful();
    }

    public function test_own_profile_opens_and_somebody_elses_does_not(): void
    {
        $company = $this->createCompany();
        $user = $this->createEmployee($company);
        $other = $this->createEmployee($company);

        foreach (['company-users/widget/user/', 'biographies/user/', 'job_offers/user/', 'user_professional_data/user/'] as $path) {
            $this->assertNotRefused($this->send($user, 'GET', $path.$user->id));
            $this->assertRefused($this->send($user, 'GET', $path.$other->id));
        }
        $this->assertNotRefused($this->send($user, 'GET', 'company-users/profile'));

        $this->assertNotRefused($this->send($user, 'GET', 'attendance/history?user_id='.$user->id));
        $this->assertRefused($this->send($user, 'GET', 'attendance/history?user_id='.$other->id));
        $this->assertRefused($this->send($user, 'GET', 'attendance/history'));
    }

    public function test_the_switch_opens_everything_again(): void
    {
        $user = $this->createEmployee($this->createCompany());
        $this->assertRefused($this->send($user, 'GET', 'companies/widget'));

        config(['api_access.enforced' => false]);

        $this->assertNotRefused($this->send($user, 'GET', 'companies/widget'));
    }

    public function test_the_switch_does_not_open_what_had_a_permission_before_the_rules(): void
    {
        $user = $this->createEmployee($this->createCompany());
        $other = $this->createEmployee(Company::query()->findOrFail($user->company_id));
        config(['api_access.enforced' => false]);

        $this->assertRefused($this->send($user, 'GET', 'users/'.$other->id));
        $this->assertRefused($this->send($user, 'POST', 'company-users/identity-data/'.$other->id));

        $labels = array_map(app(ApiAccessRules::class)->label(...), $this->audit()->apiRoutes());
        $this->assertSame([], array_diff([...config('api_access.always_enforced'), ...array_keys(config('api_access.until_enforced'))], $labels));
    }

    public function test_the_switch_opens_nothing_that_production_keeps_closed(): void
    {
        config(['api_access.enforced' => false]);
        $rules = app(ApiAccessRules::class);
        $production = require __DIR__.'/production-routes.php';
        $asked = $production['asked for a permission'];
        $open = array_flip($production['asked for nothing']);

        $opened = [];
        foreach ($this->audit()->apiRoutes() as $route) {
            $label = $rules->label($route);
            // A new address, or a repaired one, was never there for anybody
            $isNew = ! isset($asked[$label]) && ! isset($open[$label]) && array_intersect(ApiAccess::OPEN, $rules->for($route) ?? []) === [];
            if ((isset($asked[$label]) || $isNew) && ! $rules->hasOwnPermission($route) && $rules->now($route) === null) {
                $opened[] = $label;
            }
        }

        $this->assertSame([], $opened, 'Add them to always_enforced or until_enforced in config/api_access.php.');
    }

    /** The company check can be off too, so somebody new would change the records of every company. */
    public function test_while_the_rules_are_off_a_change_takes_exactly_the_permission_of_production(): void
    {
        $rules = app(ApiAccessRules::class);
        $asked = (require __DIR__.'/production-routes.php')['asked for a permission'];

        $wrong = [];
        foreach ($this->audit()->apiRoutes() as $route) {
            $label = $rules->label($route);
            if (isset($asked[$label]) && ! str_starts_with($label, 'GET ')) {
                $before = $rules->before($route);
                $now = $before === null ? ($this->audit()->permissionsOf($route) ?? []) : [Permission::{$before}()];
                if (collect($now)->sort()->values()->all() !== collect(explode('|', $asked[$label]))->sort()->values()->all()) {
                    $wrong[$label] = $asked[$label];
                }
            }
        }

        $this->assertSame([], $wrong, 'Add the permission that it had to until_enforced in config/api_access.php.');
    }

    public function test_while_the_rules_are_off_only_what_is_asked_for_changes_something(): void
    {
        $user = $this->createEmployee($this->createCompany());
        $this->grant($user, Permission::COMPANY_PROFILE_ADDRESS_UPDATE());
        $address = 'companies/company-profile/national-address';
        $this->assertNotRefused($this->send($user, 'POST', $address));

        config(['api_access.enforced' => false]);
        $this->assertRefused($this->send($user, 'POST', $address));

        $this->grant($user, Permission::COMPANY_PROFILE_ADDRESS_VIEW());
        $this->assertNotRefused($this->send($user, 'POST', $address));
    }

    public function test_nobody_gets_through_without_signing_in(): void
    {
        $company = $this->createCompany();

        $this->assertRefused($this->getJson('/api/v1/files/'.Str::uuid(), ['X-Tenant' => (string) $company->id]));
        $this->getJson('/api/v1/company-users/employees', ['X-Tenant' => (string) $company->id])->assertStatus(401);
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame([404, self::REFUSAL], [$response->status(), $response->json('error')]);
    }

    private function assertNotRefused(TestResponse $response): void
    {
        $this->assertNotSame(self::REFUSAL, $response->json('error'));
    }

    private function send(User $user, string $method, string $path): TestResponse
    {
        $path = str_starts_with($path, 'api/v1/') ? $path : 'api/v1/'.$path;

        return $this->json($method, '/'.$path, [], [
            'Authorization' => 'Bearer '.auth('api')->login($user),
            'X-Tenant' => (string) $user->company_id,
            'Lang' => 'en',
        ]);
    }
}
