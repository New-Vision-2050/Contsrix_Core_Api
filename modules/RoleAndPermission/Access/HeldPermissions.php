<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Modules\RoleAndPermission\Enums\Permission as PermissionName;
use Modules\RoleAndPermission\Models\Permission;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permissions a user holds, for rules that name a whole program. Reads the list that spatie keeps in the cache.
 */
class HeldPermissions
{
    public function __construct(private readonly PermissionRegistrar $registrar) {}

    /** @param  list<string>  $wanted  permission keys, names, or programs such as "work-panel.*" */
    public function any(User $user, array $wanted): bool
    {
        $names = [];
        $programs = [];
        foreach ($wanted as $one) {
            if (self::isProgram($one)) {
                $programs[] = $one;
            } else {
                $names[] = str_contains($one, '.') ? $one : PermissionName::{$one}();
            }
        }

        $names = self::enough($user, $names);

        return $this->holds($user, fn (Permission $permission) => in_array($permission->name, $names, true)
            || array_filter($programs, fn (string $program) => self::covers($program, $permission->name)) !== []);
    }

    /** @param  list<string>  $names  without the ones that come with them, see SeesWhatItChanges */
    public function exactly(User $user, array $names): bool
    {
        return $this->holds($user, fn (Permission $permission) => in_array($permission->name, $names, true));
    }

    /**
     * The tables made in the program settings have permissions in the database: DYNAMIC.{slug}_CREATE.
     *
     * @param  list<string>|null  $slugs  null: any table
     */
    public function onTable(User $user, ?array $slugs, string $action): bool
    {
        $endings = array_map(fn (string $one) => '_'.strtoupper($one), [$action, ...SeesWhatItChanges::actions($action)]);

        return $this->holds($user, function (Permission $permission) use ($slugs, $endings) {
            $key = (string) $permission->key;
            foreach ($endings as $ending) {
                if (str_starts_with($key, 'DYNAMIC.') && str_ends_with($key, $ending)) {
                    return $slugs === null || in_array(substr($key, strlen('DYNAMIC.'), -strlen($ending)), $slugs, true);
                }
            }

            return false;
        });
    }

    public static function isProgram(string $name): bool
    {
        return str_ends_with($name, '.*');
    }

    /**
     * "work-panel.project.*" covers "work-panel.project.view" and "work-panel.project*type.view", and not
     * "work-panel.project-settings*type.view".
     */
    public static function covers(string $program, string $name): bool
    {
        $program = substr($program, 0, -2);

        return $program !== ''
            && str_starts_with($name, $program)
            && in_array($name[strlen($program)] ?? '', ['.', '*'], true);
    }

    /**
     * The permissions that are enough for this user where these are asked for: also the ones that change what these show, and
     * without the ones that don't count for them. While the rules are off, only the ones that are asked for.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function enough(User $user, array $names): array
    {
        $outside = self::namesOutsideCentral($user);
        $all = AccessSwitches::rules() ? SeesWhatItChanges::names($names) : $names;

        return array_values(array_filter(
            $all,
            // While the company check is off, changing companies doesn't show them either
            fn (string $name) => ! $outside($name) && (AccessSwitches::companies() || in_array($name, $names, true) || ! self::isAboutAllCompanies($name)),
        ));
    }

    /** Programs that are about all the companies, see `central_only` in config/api_access.php */
    private static function isAboutAllCompanies(string $name): bool
    {
        foreach (config('api_access.central_only') as $program) {
            if (self::covers($program, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells the permissions that don't count for this user: the ones about all the companies, for a user of one of them.
     *
     * @return callable(string): bool
     */
    private static function namesOutsideCentral(User $user): callable
    {
        $isCentral = null;

        return function (string $name) use ($user, &$isCentral): bool {
            return AccessSwitches::companies()
                && self::isAboutAllCompanies($name)
                && ! ($isCentral ??= CompanyRecords::isOfCentralCompany($user));
        };
    }

    /** @param  callable(Permission): bool  $wanted */
    private function holds(User $user, callable $wanted): bool
    {
        $outside = self::namesOutsideCentral($user);
        $roleIds = array_flip($user->roles->pluck('id')->map(strval(...))->all());
        $direct = array_flip($user->permissions->pluck('id')->map(strval(...))->all());

        return $this->registrar->getPermissions()->contains(
            fn (Permission $permission) => $permission->status
                && $wanted($permission)
                && ! $outside($permission->name)
                && (isset($direct[(string) $permission->id])
                    || $permission->roles->contains(fn ($role) => isset($roleIds[(string) $role->id])))
        );
    }
}
