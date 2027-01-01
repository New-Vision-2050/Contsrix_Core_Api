<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Services;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;

/**
 * Reads the permission names in the config and the permission middleware of every API route, and reports what
 * does not add up. Nothing here touches the database.
 *
 * Used by `php artisan permissions:audit` and by the permission tests.
 */
class PermissionAudit
{
    /** main-program.sub-program.action, or main-program.sub-program*feature.action */
    public const NAME_FORMAT = '/^[a-z][a-z0-9-]*\.[a-z][a-z0-9-]*(?:\*[a-z][a-z0-9-]*)?\.[a-z][a-z0-9-]*$/';

    private const API_PREFIX = 'api/v1/';

    private const READ_ACTIONS = ['view', 'list'];

    /**
     * Old names that a few routes still ask for. They are in no config file, so only a super admin gets through.
     * They are told apart from a new typo, which is an error.
     */
    public const OLD_NAMES = ['view_attendance_constraints', 'view-attendance-reports', 'view-team-attendance'];

    public function __construct(private readonly Router $router, private readonly ApiAccessRules $rules) {}

    /**
     * @return array{
     *     permissions: array{keys: int, names: int, duplicate_names: list<string>, bad_names: list<string>},
     *     routes: array{total: int, signed_in_only: int, with_permission: int, with_rule: int, public: int},
     *     problems: array<string, list<string>>
     * }
     */
    public function run(): array
    {
        $config = (array) config('permissions.permissions', []);
        $names = array_values($config);
        $known = array_flip($names);

        $routes = ['total' => 0, 'signed_in_only' => 0, 'with_permission' => 0, 'with_rule' => 0, 'public' => 0];
        $problems = ['no_rule' => [], 'unknown_rule' => [], 'unknown_permission' => [], 'old_name' => [], 'repeated_permission' => [], 'write_accepts_view' => []];

        foreach ($this->apiRoutes() as $route) {
            $routes['total']++;
            $label = $this->label($route);
            $listed = $this->permissionsOf($route);
            $rule = $this->rules->for($route);

            if ($rule === null && ! $this->rules->hasOwnPermission($route)) {
                $problems['no_rule'][] = $label;
            }
            foreach ($rule ?? [] as $part) {
                if (! ApiAccess::isKnown($part)) {
                    $problems['unknown_rule'][] = "{$label} {$part}";
                }
            }

            if (! $this->signedIn($route)) {
                $routes['public']++;

                continue;
            }

            $routes['signed_in_only']++;
            if ($listed === null) {
                $routes['with_rule']++;

                continue;
            }

            $routes['with_permission']++;

            if (count($listed) !== count(array_unique($listed))) {
                $problems['repeated_permission'][] = $label;
            }

            foreach (array_unique($listed) as $name) {
                if (isset($known[$name])) {
                    continue;
                }

                $problems[in_array($name, self::OLD_NAMES, true) ? 'old_name' : 'unknown_permission'][] = "{$label} {$name}";
            }

            if ($this->writes($route) && array_filter($listed, fn (string $name) => in_array($this->action($name), self::READ_ACTIONS, true)) !== []) {
                $problems['write_accepts_view'][] = $label;
            }
        }

        return [
            'permissions' => [
                'keys' => count($config),
                'names' => count(array_unique($names)),
                'duplicate_names' => array_values(array_unique(array_diff_assoc($names, array_unique($names)))),
                'bad_names' => array_values(array_filter($names, fn (string $name) => ! preg_match(self::NAME_FORMAT, $name))),
            ],
            'routes' => $routes,
            'problems' => $problems,
        ];
    }

    /**
     * The keys that the screens check, such as PROJECT_TYPE_CREATE.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys((array) config('permissions.permissions', []));
    }

    /**
     * The routes that follow a rule of Config/access.php, and which.
     *
     * @return array<string, string> "GET company-users/employees" => "group:employees"
     */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->apiRoutes() as $route) {
            if (($rule = $this->rules->for($route)) !== null) {
                $rules[$this->label($route)] = implode(', ', $rule);
            }
        }
        ksort($rules);

        return $rules;
    }

    /**
     * The permissions a route accepts, any one of them. Null: the route asks for no permission.
     *
     * @return list<string>|null
     */
    public function permissionsOf(Route $route): ?array
    {
        $names = null;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && preg_match('/^permission:(.+)$/', $middleware, $found)) {
                $names = [...($names ?? []), ...explode('|', $found[1])];
            }
        }

        return $names;
    }

    /** @return list<Route> */
    public function apiRoutes(): array
    {
        return array_values(array_filter(
            $this->router->getRoutes()->getRoutes(),
            fn (Route $route) => str_starts_with($route->uri(), self::API_PREFIX),
        ));
    }

    /** "GET company-users/employees" */
    public function label(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        return implode('|', $methods).' '.substr($route->uri(), strlen(self::API_PREFIX));
    }

    private function signedIn(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:'))) {
                return true;
            }
        }

        return false;
    }

    private function writes(Route $route): bool
    {
        return array_diff($route->methods(), ['GET', 'HEAD']) !== [];
    }

    private function action(string $name): string
    {
        return substr($name, (int) strrpos($name, '.') + 1);
    }
}
