<?php

declare(strict_types=1);

namespace Modules\Assistant\Providers;

use BasePackage\Shared\Module\ModuleServiceProvider;
use Illuminate\Support\Facades\Route;
use Modules\Assistant\Commands\ReportCommand;
use Modules\Assistant\Services\ToolRegistry;
use Modules\Assistant\Tools\GetAttendanceTool;
use Modules\Assistant\Tools\GetLeavesTool;
use Modules\Assistant\Tools\SearchClientRequestsTool;
use Modules\Assistant\Tools\SearchEmployeesTool;
use Modules\Assistant\Tools\SearchProjectsTool;
use Modules\Assistant\Tools\SearchTasksTool;

class AssistantServiceProvider extends ModuleServiceProvider
{
    /** The only things the assistant can do. A tool that is not here does not exist for it. */
    private const TOOLS = [
        SearchEmployeesTool::class,
        GetAttendanceTool::class,
        GetLeavesTool::class,
        SearchProjectsTool::class,
        SearchTasksTool::class,
        SearchClientRequestsTool::class,
    ];

    public static function getModuleName(): string
    {
        return 'Assistant';
    }

    public function boot(): void
    {
        $this->registerMigrations();
        $this->commands([ReportCommand::class]);
    }

    public function register(): void
    {
        $this->registerConfig();
        $this->registerRoutes();
        $this->app->bind(ToolRegistry::class, fn ($app) => new ToolRegistry(
            array_map(fn (string $tool) => $app->make($tool), self::TOOLS),
        ));
    }

    public function mapRoutes(): void
    {
        Route::prefix('api/v1/assistant')
            ->middleware('api')
            ->group($this->getModulePath().'/Resources/routes/api.php');
    }
}
