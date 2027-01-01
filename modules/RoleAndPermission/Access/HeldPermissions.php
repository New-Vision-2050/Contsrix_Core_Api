<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Enums\Permission as PermissionName;
use Modules\RoleAndPermission\Models\Permission;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permissions a user holds, for rules that name a whole program. Reads the list that spatie keeps in the cache.
 */
class HeldPermissions
{
    private const SECTION_ROLES = [
        'client' => CompanyUserRole::CLIENT,
        'broker' => CompanyUserRole::BROKER,
        'employee' => CompanyUserRole::EMPLOYEE,
    ];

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

        $names = SeesWhatItChanges::names($names);

        return $this->holds($user, fn (Permission $permission) => in_array($permission->name, $names, true)
            || array_filter($programs, fn (string $program) => self::covers($program, $permission->name)) !== []);
    }

    /** The tables made in the program settings have permissions in the database: DYNAMIC.{slug}_CREATE. */
    public function anyOfSection(User $user, string $section, string $action): bool
    {
        $endings = array_map(fn (string $one) => '_'.strtoupper($one), [$action, ...SeesWhatItChanges::actions($action)]);
        $slugs = null;
        if ($section !== 'any') {
            $slugs = SubEntity::query()
                ->whereHas('registrationForm', fn ($form) => $form->where('company_user_role_map', self::SECTION_ROLES[$section]->value))
                ->pluck('slug')
                ->all();
        }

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

    /** @param  callable(Permission): bool  $wanted */
    private function holds(User $user, callable $wanted): bool
    {
        $roleIds = array_flip($user->roles->pluck('id')->map(strval(...))->all());
        $direct = array_flip($user->permissions->pluck('id')->map(strval(...))->all());

        return $this->registrar->getPermissions()->contains(
            fn (Permission $permission) => $permission->status
                && $wanted($permission)
                && (isset($direct[(string) $permission->id])
                    || $permission->roles->contains(fn ($role) => isset($roleIds[(string) $role->id])))
        );
    }
}
