<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Modules\User\Middleware\SupportManagersAccess;
use RuntimeException;

/**
 * The rules in every module's Config/access.php, and which route each one belongs to. See config/api_access.php.
 */
class ApiAccessRules
{
    public const PREFIX = 'api/v1/';

    /** Everything that is an API, also of a package that puts its routes beside ours */
    private const COVERED = 'api/';

    /** @var array<string, list<string>>|null */
    private ?array $rules = null;

    /** @var array<string, string>|null */
    private ?array $before = null;

    public function covers(Route $route): bool
    {
        return str_starts_with($route->uri(), self::COVERED);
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

    /** "GET company-users/employees", and "GET api/base-package" for a route outside api/v1 */
    public function label(Route $route): string
    {
        return $route->methods()[0].' '.Str::chopStart($route->uri(), self::PREFIX);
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

    /**
     * What counts at this moment: the rule, or while the rules are switched off, what was asked before them.
     *
     * @return list<string>|null null: nothing, whoever is signed in gets through
     */
    public function now(Route $route): ?array
    {
        if (AccessSwitches::rules() || in_array($this->label($route), config('api_access.always_enforced', []), true)) {
            return $this->for($route) ?? ['closed'];
        }

        $before = $this->before($route);

        return $before === null ? null : array_map(fn (string $name) => "exactly:{$name}", $before);
    }

    /** @return list<string>|null the permissions, one of which the route asked for before the rules */
    public function before(Route $route): ?array
    {
        $this->before ??= require __DIR__.'/before-the-rules.php';
        $names = $this->before[$this->label($route)] ?? null;

        return $names === null ? null : explode('|', $names);
    }
}
