<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Routing\Route;
use Modules\User\Middleware\SupportManagersAccess;
use RuntimeException;

/**
 * The rules in every module's Config/access.php, and which route each one belongs to. See config/api_access.php.
 */
class ApiAccessRules
{
    public const PREFIX = 'api/v1/';

    /** @var array<string, list<string>>|null */
    private ?array $rules = null;

    public function covers(Route $route): bool
    {
        return str_starts_with($route->uri(), self::PREFIX);
    }

    /** The route asks for a permission itself, so the rules have nothing to add. */
    public function hasOwnPermission(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware)
                && (str_starts_with($middleware, 'permission:') || $middleware === SupportManagersAccess::class)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string>|null null: nobody has said who may call this route */
    public function for(Route $route): ?array
    {
        return $this->all()[$this->label($route)] ?? null;
    }

    /** "GET company-users/employees" */
    public function label(Route $route): string
    {
        return $route->methods()[0].' '.substr($route->uri(), strlen(self::PREFIX));
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->rules ??= $this->load();
    }

    /** @return array<string, list<string>> */
    private function load(): array
    {
        $rules = [];
        foreach (glob(base_path('modules/*/Config/access.php')) ?: [] as $file) {
            foreach (require $file as $label => $rule) {
                if (isset($rules[$label])) {
                    throw new RuntimeException("Two modules have an access rule for [{$label}].");
                }
                $rules[$label] = array_values((array) $rule);
            }
        }

        return $rules;
    }
}
