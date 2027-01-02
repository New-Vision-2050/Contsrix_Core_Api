<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Support\Sounds;
use Modules\Assistant\Support\Words;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Models\Permission as PermissionModel;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;

/**
 * The employees one user may ask about: their own company, and only their branches.
 * Every tool that returns something about an employee starts here.
 */
class EmployeeScope
{
    /** So many names are compared by their sound, when nobody has the name as it was written. */
    private const COMPARED = 3000;

    /**
     * @param  array{name?: string|null, branch?: string|null, job_title?: string|null, status?: string|null}  $filters
     * @return Builder<User>
     */
    public function query(Viewer $viewer, array $filters = []): Builder
    {
        $status = $filters['status'] ?? null;

        $query = User::query()
            ->where('users.company_id', $viewer->user->company_id)
            ->whereHas('companyUserCompanies', fn ($companies) => $this->asEmployee($companies)
                ->when($status, fn ($query) => $query->where('status', $status === 'active' ? '1' : '0')));

        if ($viewer->branchIds !== null) {
            $query->where(fn (Builder $visible) => $visible
                ->whereHas('userProfessionalData', fn ($data) => $data->whereIn('branch_id', $viewer->branchIds))
                ->orWhere('users.id', (string) $viewer->user->id));
        }

        $named = fn (Builder $users, ?string $name) => array_reduce(Words::patterns($name), fn (Builder $users, string $word) => $users->where('users.name', 'like', $word), $users);
        $name = $filters['name'] ?? null;
        $short = Words::withoutAnd($name);
        $isThere = fn (?string $name) => $named(clone $query, $name)->exists();
        if (filled($name) && ! $isThere($name) && ($short === null || ! $isThere($short))) {
            $alike = Sounds::like((clone $query)->limit(self::COMPARED)->pluck('users.name', 'users.id'), $name);
            $query->whereIn('users.id', $alike->keys()->all());
        } else {
            $named($query, $short !== null && ! $isThere($name) ? $short : $name);
        }

        foreach (Words::patterns($filters['branch'] ?? null) as $word) {
            $query->whereHas('userProfessionalData.branch', fn ($branch) => $branch->where('name', 'like', $word));
        }

        foreach (Words::patterns($filters['job_title'] ?? null) as $word) {
            $query->whereHas('userProfessionalData.jobTitle.translations', fn ($translation) => $translation
                ->where('field', 'name')->where('content', 'like', $word));
        }

        return $query;
    }

    /**
     * The dashboard opens an employees screen with the permission of its sidebar section
     * ("DYNAMIC.{slug}_LIST"), or with the permission of the users screen.
     *
     * @param  string  $action  LIST, CREATE, UPDATE or DELETE
     * @return list<string>
     */
    public function permissions(string $action, string $usersPermission, CompanyUserRole $role = CompanyUserRole::EMPLOYEE): array
    {
        $sections = SubEntity::query()
            ->whereHas('registrationForm', fn ($form) => $form->where('company_user_role_map', $role->value))
            ->pluck('slug')
            ->filter()
            ->map(fn (string $slug) => "DYNAMIC.{$slug}_{$action}");

        return [$usersPermission, ...PermissionModel::query()->whereIn('key', $sections)->pluck('name')->all()];
    }

    /**
     * The branches this user may put an employee in.
     *
     * @return Collection<int, string> id => name
     */
    public function branches(Viewer $viewer): Collection
    {
        return ManagementHierarchy::query()
            ->where('company_id', $viewer->user->company_id)
            ->where('type', 'branch')
            ->when($viewer->branchIds !== null, fn ($query) => $query->whereIn('id', $viewer->branchIds))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    /** An employee belongs to a management. Saving one in a branch without a main management fails. */
    public function assertTakesEmployees(int|string $branchId, string $name, Viewer $viewer): void
    {
        $hasMainManagement = ManagementHierarchy::query()
            ->where(['company_id' => $viewer->user->company_id, 'parent_id' => $branchId, 'type' => 'management', 'is_main' => 1])
            ->exists();

        throw_unless($hasMainManagement, new NotReady(__('assistant.employee.branch_not_ready', ['branch' => $name])));
    }

    /** @return array<string, Closure> for with(): what statusOf() reads */
    public function withCompanyRow(): array
    {
        return ['companyUserCompanies' => fn ($companies) => $this->asEmployee($companies)];
    }

    public function statusOf(User $employee): string
    {
        return (string) $employee->companyUserCompanies->first()?->getRawOriginal('status') === '1' ? 'active' : 'inactive';
    }

    /** One row per company and role: a person can also be a client, or work for another company. */
    public function asEmployee($companies)
    {
        return $companies
            ->where('company_id', tenant('id'))
            ->where('role', (string) CompanyUserRole::EMPLOYEE->value);
    }
}
