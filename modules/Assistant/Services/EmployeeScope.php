<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Support\Words;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\User\Models\User;

/**
 * The employees one user may ask about: their own company, and only their branches.
 * Every tool that returns something about an employee starts here.
 */
class EmployeeScope
{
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

        foreach (Words::patterns($filters['name'] ?? null) as $word) {
            $query->where('users.name', 'like', $word);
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

    /** One row per company and role: a person can also be a client, or work for another company. */
    public function asEmployee($companies)
    {
        return $companies
            ->where('company_id', tenant('id'))
            ->where('role', (string) CompanyUserRole::EMPLOYEE->value);
    }
}
