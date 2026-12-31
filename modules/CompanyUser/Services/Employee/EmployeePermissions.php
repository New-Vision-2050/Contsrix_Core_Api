<?php

declare(strict_types=1);

namespace Modules\CompanyUser\Services\Employee;

use App\Http\Middleware\PermissionMiddleware;
use Illuminate\Http\Request;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\RoleAndPermission\Models\Permission as PermissionModel;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;
use Spatie\Permission\Exceptions\UnauthorizedException;

/**
 * Who may write employees. The dashboard shows the employee screens through the permissions of the
 * sub entities that use the employee form (key "DYNAMIC.{slug}_{ACTION}"), and through the users
 * permissions; the API accepts the same ones.
 */
class EmployeePermissions
{
    private const SUB_ENTITY_ACTIONS = [
        'create' => ['CREATE'],
        'update' => ['UPDATE'],
        'status' => ['UPDATE', 'ACTIVATE'],
    ];

    /**
     * @return list<string>
     */
    public function namesFor(string $action): array
    {
        $static = match ($action) {
            'create' => [Permission::USER_CREATE()],
            'update' => [Permission::USER_UPDATE()],
            'status' => [Permission::USER_UPDATE(), Permission::SUB_ENTITY_UPDATE()],
        };

        $slugs = SubEntity::query()
            ->whereHas('registrationForm', fn ($query) => $query->where('company_user_role_map', CompanyUserRole::EMPLOYEE->value))
            ->pluck('slug')
            ->filter();

        $keys = $slugs->flatMap(fn (string $slug) => array_map(
            fn (string $subEntityAction) => "DYNAMIC.{$slug}_{$subEntityAction}",
            self::SUB_ENTITY_ACTIONS[$action],
        ));

        return array_values(array_unique([
            ...$static,
            ...PermissionModel::query()->whereIn('key', $keys)->pluck('name')->all(),
        ]));
    }

    /**
     * Same answer as the route middleware, so the rules for super admins and disabled permissions
     * stay in one place.
     */
    public function allows(User $user, string $action): bool
    {
        if ((string) $user->id !== (string) auth()->id()) {
            return false;
        }

        try {
            return (bool) app(PermissionMiddleware::class)->handle(
                Request::create('/'),
                static fn (): bool => true,
                implode('|', $this->namesFor($action)),
            );
        } catch (UnauthorizedException) {
            return false;
        }
    }
}
