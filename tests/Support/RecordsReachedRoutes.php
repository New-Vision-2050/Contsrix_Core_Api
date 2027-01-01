<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Route;
use Modules\RoleAndPermission\Access\ApiAccessRules;

/**
 * Stops every request just before its controller, and remembers which routes got that far.
 */
class RecordsReachedRoutes implements ControllerDispatcher
{
    /** @var list<string> "GET company-users/employees" */
    public array $routes = [];

    public function dispatch(Route $route, $controller, $method)
    {
        $this->routes[] = app(ApiAccessRules::class)->label($route);

        return response()->json();
    }

    public function getMiddleware($controller, $method): array
    {
        return [];
    }
}
