<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\RoleAndPermission\Enums\Permission;
use Tests\Support\ReadsRoutePermissions;
use Tests\TestCase;

/**
 * `->permission(A, B)` on a route means "A or B". Spatie registers its own `permission` macro that reads only the
 * first argument; the routes of the modules that boot before ours used to get that one.
 */
class PermissionRouteMacroTest extends TestCase
{
    use ReadsRoutePermissions;

    public function test_the_macro_keeps_every_permission_it_is_given(): void
    {
        $route = Route::get('/__macro/many', fn () => 'ok')->permission('a.b*c.list', 'a.b*c.view', 'a.b*c.update');

        $this->assertSame(['permission:a.b*c.list|a.b*c.view|a.b*c.update'], $this->permissionMiddleware($route));
    }

    public function test_the_macro_takes_an_array_and_drops_a_name_given_twice(): void
    {
        $route = Route::get('/__macro/array', fn () => 'ok')->permission(['a.b*c.list', 'a.b*c.view'], 'a.b*c.list');

        $this->assertSame(['permission:a.b*c.list|a.b*c.view'], $this->permissionMiddleware($route));
    }

    public function test_the_macro_is_defined_before_any_module_boots_its_routes(): void
    {
        // A module loads its routes right after its own boot(). AppServiceProvider sets the macro in its boot(),
        // so it has to come before every module provider in the list.
        $order = array_map(fn (ServiceProvider $provider) => $provider::class, $this->registeredProviders());

        $app = array_search(AppServiceProvider::class, $order, true);
        $this->assertIsInt($app, 'AppServiceProvider is not registered');

        $modules = array_keys(array_filter($order, fn (string $class) => str_starts_with($class, 'Modules\\')));
        $this->assertNotEmpty($modules);
        $this->assertLessThan(min($modules), $app, 'A module provider boots before AppServiceProvider.');
    }

    public function test_routes_that_list_several_permissions_register_all_of_them(): void
    {
        // One route from each module group that lists more than one, including modules that boot early.
        $expected = [
            'GET companies/company-profile/company-address' => [
                Permission::COMPANY_VIEW(), Permission::COMPANY_PROFILE_ADDRESS_VIEW(), Permission::COMPANY_PROFILE_BRANCH_VIEW(),
            ],
            'GET management_hierarchies/{id}' => [
                Permission::ORGANIZATION_BRANCH_VIEW(), Permission::ORGANIZATION_MANAGEMENT_VIEW(),
            ],
            'GET ecommerce/dashboard/banners/{id}' => [
                Permission::ECOMMERCE_BANNER_VIEW(), Permission::ECOMMERCE_BANNER_UPDATE(),
            ],
            'GET client-requests' => [
                Permission::CLIENT_REQUEST_LIST(), Permission::PRICE_OFFER_LIST(),
            ],
        ];

        foreach ($expected as $label => $names) {
            $this->assertEqualsCanonicalizing($names, $this->accepted($label), $label);
        }
    }

    /** @return list<string> */
    private function permissionMiddleware(\Illuminate\Routing\Route $route): array
    {
        return array_values(array_filter($route->middleware(), fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'permission:')));
    }

    /** @return list<ServiceProvider> in the order they were registered, which is the order they boot */
    private function registeredProviders(): array
    {
        $property = new \ReflectionProperty($this->app, 'serviceProviders');
        $property->setAccessible(true);

        return array_values($property->getValue($this->app));
    }
}
