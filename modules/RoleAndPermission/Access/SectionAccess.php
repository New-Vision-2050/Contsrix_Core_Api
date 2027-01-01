<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\SubEntity\Models\RegistrationForm;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;

/**
 * The tables of employees, clients and brokers share many APIs. This finds which of the tables a request is about, so
 * that the permission on one of them doesn't open the others.
 */
class SectionAccess
{
    private const ROLES = [
        'client' => CompanyUserRole::CLIENT,
        'broker' => CompanyUserRole::BROKER,
        'employee' => CompanyUserRole::EMPLOYEE,
    ];

    /** Found from the request, see `section:` in config/api_access.php. */
    private const ASKED = ['form', 'role', 'user'];

    public function __construct(private readonly HeldPermissions $held) {}

    /** @return list<string> */
    public static function words(): array
    {
        return ['any', ...array_keys(self::ROLES), ...self::ASKED];
    }

    public function allows(User $user, string $section, string $action, Request $request): bool
    {
        $slugs = match ($section) {
            'any' => null,
            'form' => $this->ofForm($request),
            'role' => $this->ofRole($request, $user),
            'user' => $this->ofUser($request, $user),
            default => self::ofRoles([self::ROLES[$section]->value]),
        };

        return $slugs !== [] && $this->held->onTable($user, $slugs, $action);
    }

    /** @return list<string> */
    private function ofForm(Request $request): array
    {
        $formId = self::asked($request, ['registration_form_id']);
        $form = $formId === null ? null : RegistrationForm::query()->find($formId);
        if ($form === null) {
            return [];
        }

        // A form of employees, clients or brokers answers with all of them, whichever table the request names.
        return $form->company_user_role_map !== null
            ? self::ofRoles([(int) $form->company_user_role_map])
            : SubEntity::query()->whereKey(self::asked($request, ['sub_entity_id']))->pluck('slug')->all();
    }

    /**
     * Only in the caller's own company: a manager for another one takes the permissions on companies.
     *
     * @return list<string>
     */
    private function ofRole(Request $request, User $user): array
    {
        $companyId = self::asked($request, ['company_id'], $user->company_id);
        $role = self::asked($request, ['role_id', 'role'], CompanyUserRole::EMPLOYEE->value);

        return $role !== null && (string) $companyId === (string) $user->company_id ? self::ofRoles([(int) $role]) : [];
    }

    /**
     * The tables that the person in the address is in.
     *
     * @return list<string>
     */
    private function ofUser(Request $request, User $user): array
    {
        $id = $request->route('id') ?? $request->route('user_id');
        if (! is_string($id) || $id === '') {
            return [];
        }

        $roles = DB::table('company_users_companies')
            ->where('company_id', $user->company_id)
            ->whereIn('global_company_user_id', [
                $id,
                ...DB::table('users')->where('id', $id)->where('company_id', $user->company_id)->pluck('global_company_user_id'),
            ])
            ->pluck('role')
            ->map(fn ($role) => (int) $role)
            ->all();

        return $roles === [] ? [] : self::ofRoles($roles);
    }

    /**
     * @param  list<int>  $roles
     * @return list<string>
     */
    private static function ofRoles(array $roles): array
    {
        return SubEntity::query()
            ->whereHas('registrationForm', fn ($form) => $form->whereIn('company_user_role_map', $roles))
            ->pluck('slug')
            ->all();
    }

    /**
     * One plain value. Two different ones, in the address and in the body, count as none.
     *
     * @param  list<string>  $names  names of the same thing
     */
    private static function asked(Request $request, array $names, mixed $default = null): mixed
    {
        $values = [];
        foreach ($names as $name) {
            array_push($values, $request->query($name), $request->isJson() ? $request->json($name) : $request->post($name));
        }
        $values = array_values(array_filter($values, fn ($value) => $value !== null && $value !== ''));
        if ($values === []) {
            return $default;
        }
        if (array_filter($values, fn ($value) => ! is_scalar($value)) !== []) {
            return null;
        }

        return count(array_unique(array_map(strval(...), $values))) === 1 ? $values[0] : null;
    }
}
