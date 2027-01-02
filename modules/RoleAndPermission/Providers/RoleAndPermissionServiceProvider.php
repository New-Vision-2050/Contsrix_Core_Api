<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Providers;

use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use BasePackage\Shared\Module\ModuleServiceProvider;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Modules\RoleAndPermission\Commands\SyncCompanyPermissionsCommand;
use Modules\RoleAndPermission\Commands\SyncCompanyRolesCommand;
use Modules\RoleAndPermission\Commands\ManageModulePermissionsCommand;
use Modules\RoleAndPermission\Commands\PermissionsAuditCommand;
use Modules\RoleAndPermission\Commands\PermissionsGapsCommand;
use Modules\RoleAndPermission\Commands\PermissionsRefusalsCommand;
use Modules\RoleAndPermission\Commands\PermissionsRestoreCommand;
use Modules\RoleAndPermission\Commands\UpdatePermissionNamesCommand;
use Modules\RoleAndPermission\Middleware\EnforceApiAccess;
use Modules\RoleAndPermission\Services\PermissionConfigService;

class RoleAndPermissionServiceProvider extends ModuleServiceProvider
{
    /**
     * @var string[]
     */
    protected array $commands = [
        SyncCompanyPermissionsCommand::class,
        SyncCompanyRolesCommand::class,
        ManageModulePermissionsCommand::class,
        UpdatePermissionNamesCommand::class,
        PermissionsAuditCommand::class,
        PermissionsGapsCommand::class,
        PermissionsRefusalsCommand::class,
        PermissionsRestoreCommand::class,
    ];

    public static function getModuleName(): string
    {
        return 'RoleAndPermission';
    }

    public function boot(): void
    {
        $this->registerTranslations();
        $this->registerMigrations();
        $this->registerCommands();
//        Gate::before(function ($user, $ability) {
//            return $user->hasRole('super-admin') ||  $user->hasRole('admin' ) || (auth()->check() && auth()->user()->is_owner == 1) ? true : null;
//        });

        static::registerRouteMacros();
        $this->app->booted(fn () => $this->closeApiRoutes());
    }

    /**
     * Every API route ends with the access check, whatever its own file says: no permission and no rule, no answer.
     * It is added to the routes, and not to the `api` group, because it has to run after the company is known. Cached
     * routes already have it.
     */
    private function closeApiRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if ($this->app->make(ApiAccessRules::class)->covers($route)) {
                $route->middleware(EnforceApiAccess::class);
            }
        }
    }

    /**
     * `->permission(A, B, C)` on a route: the user needs any one of them.
     *
     * Spatie registers its own `permission` macro in its boot(), and it only reads the first argument. A module
     * loads its routes right after its own boot(), so this must already be in place before the first module boots:
     * AppServiceProvider calls it, and this provider calls it again. Registering it twice is harmless.
     */
    public static function registerRouteMacros(): void
    {
        IlluminateRoute::macro('permission', function (...$permissions) {
            $permissions = collect($permissions)
                ->flatten()
                ->map(fn ($permission) => $permission instanceof \UnitEnum ? $permission->value : $permission)
                ->unique()
                ->values()
                ->all();

            return $this->middleware("permission:" . implode('|', $permissions));
        });
    }

    public function register(): void
    {
        $this->registerConfig(); // Moved here to load before routes
        $this->app->singleton(ApiAccessRules::class);
        $this->registerRoutes();
    }

    public function mapRoutes(): void
    {
        Route::prefix('api/v1/role_and_permissions')
            ->middleware('api')
            ->group($this->getModulePath() . '/Resources/routes/api.php');
    }

    /**
     * Register commands.
     *
     * @return void
     */
    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands($this->commands);
        }
    }

    protected function registerConfig(): void
    {
        // Register merged permissions from all modules
        $mergedConfig = PermissionConfigService::getMergedConfig();
        config(['permissions' => $mergedConfig]);

        // Also merge the original permissions file for backward compatibility
        $this->mergeConfigFrom(
            $this->getModulePath() . '/Config/permissions.php', 'permissions'
        );
    }
}
