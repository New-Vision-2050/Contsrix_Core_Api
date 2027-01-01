<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\RoleAndPermission\Access\HeldPermissions;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\CreatesCompanies;
use Tests\Support\ReadsRoutePermissions;
use Tests\Support\RecordsReachedRoutes;
use Tests\TestCase;

/**
 * Every permission of the system, held alone, opens every route that lists it, and the lists its forms are filled with.
 */
class OnePermissionAtATimeTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;
    use ReadsRoutePermissions;

    private const REFUSAL = 'User does not have the right permissions.';

    private const PARTS = 8;

    /** @return array<string, array{int}> */
    public static function parts(): array
    {
        $parts = [];
        for ($part = 0; $part < self::PARTS; $part++) {
            $parts['part '.($part + 1)] = [$part];
        }

        return $parts;
    }

    #[DataProvider('parts')]
    public function test_it_opens_what_it_should(int $part): void
    {
        $this->app->instance(ControllerDispatcher::class, new RecordsReachedRoutes);
        $user = $this->createEmployee($this->createCentralCompany());
        $this->grant($user, 'test.one.permission');
        $roleId = DB::table('model_has_roles')->where('model_uuid', (string) $user->id)->value('role_id');
        $routes = $this->routesByPermission();
        $refused = [];
        $tried = 0;

        foreach (array_values(config('permissions.permissions')) as $number => $name) {
            if ($number % self::PARTS !== $part || ! isset($routes[$name])) {
                continue;
            }

            $this->holdOnly($roleId, $name);
            foreach ($routes[$name] as $label => [$method, $uri]) {
                $path = preg_replace_callback('/\{\w+\??\}/', static fn () => (string) Str::uuid(), $uri);
                $tried++;
                if ($this->send($user, $method, $path) === self::REFUSAL) {
                    $refused[] = "{$name}: {$label}";
                }
            }
        }

        $this->assertSame([], $refused);
        $this->assertGreaterThan(50, $tried);
    }

    /** @return array<string, array<string, array{string, string}>> permission name => route label => method and uri */
    private function routesByPermission(): array
    {
        $rules = app(ApiAccessRules::class);
        $names = (array) config('permissions.permissions');
        $routes = [];
        $groups = [];

        foreach ($this->audit()->apiRoutes() as $route) {
            $to = [$route->methods()[0], $route->uri()];
            $label = $rules->label($route);
            foreach ($this->audit()->permissionsOf($route) ?? [] as $name) {
                $routes[$name][$label] = $to;
            }
            foreach ($rules->for($route) ?? [] as $part) {
                if (isset($names[$part])) {
                    $routes[$names[$part]][$label] = $to;
                } elseif (str_starts_with($part, 'group:')) {
                    // One route of the group is enough: they all ask the same question.
                    $groups[substr($part, 6)] ??= [$label, $to];
                }
            }
        }

        foreach ($groups as $group => [$label, $to]) {
            foreach (ApiAccess::group($group) as $one) {
                foreach ($names as $key => $name) {
                    if ($one === $key || (HeldPermissions::isProgram($one) && HeldPermissions::covers($one, $name))) {
                        $routes[$name][$label] = $to;
                    }
                }
            }
        }

        return $routes;
    }

    private function holdOnly(string $roleId, string $name): void
    {
        $id = DB::table('permissions')->where('name', $name)->value('id');
        if ($id === null) {
            DB::table('permissions')->insert(['id' => $id = (string) Str::uuid(), 'name' => $name, 'guard_name' => 'api', 'status' => 1]);
        }
        DB::table('role_has_permissions')->where('role_id', $roleId)->update(['permission_id' => $id]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function send(User $user, string $method, string $path): ?string
    {
        return $this->json($method, '/'.$path, [], [
            'Authorization' => 'Bearer '.auth('api')->login($user->fresh()),
            'X-Tenant' => (string) $user->company_id,
        ])->json('error');
    }
}
