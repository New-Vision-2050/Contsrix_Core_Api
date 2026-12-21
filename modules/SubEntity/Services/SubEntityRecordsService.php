<?php

declare(strict_types=1);

namespace Modules\SubEntity\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\UserInfo\UserProfessionalData\Models\UserProfessionalData;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\CompanyUser\Enum\CompanyUserStatus;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\CompanyUser\Repositories\CompanyUserRepository;
use Modules\User\Models\User;
use Ramsey\Uuid\Uuid;

class SubEntityRecordsService
{
    protected $mappedRegistrationForms = [
        CompanyUserRole::BROKER->value,
        CompanyUserRole::EMPLOYEE->value,
        CompanyUserRole::CLIENT->value,
    ];

    public function __construct(
        protected SuperEntityService $superEntityService,
        protected SubEntityCRUDService $subEntityCRUDService,
        protected CompanyUserRepository $companyUserRepository,
        protected RegistrationFormCRUDService $registrationFormCRUDService,
        protected SubEntityEmployeeAttendanceStatusService $employeeAttendanceStatusService
    ) {}

    public function getRecords(string $subEntityId, string $registrationFormId, $branchId = null, $page = 1, $perPage = 10): array|Collection|LengthAwarePaginator
    {
        $registrationForm = $this->registrationFormCRUDService->getById($registrationFormId);

        if (in_array($registrationForm->company_user_role_map, $this->mappedRegistrationForms)) {
            return $this->getMappedRecords($page, $perPage, $registrationForm->company_user_role_map, $branchId);
        }

        // get sub_entity
        $sub_entity = $this->subEntityCRUDService->get(Uuid::fromString($subEntityId));
        // get super entity model
        $model = $this->getSuperEntityModel($sub_entity->super_entity);
        $query = $model::query();
        if ($model === User::class) {
            $query->whereHas('companyUserCompanies', function ($q) use ($registrationForm, $subEntityId) {
                $q->where('role', $registrationForm->company_user_role_map)
                    ->where('sub_entity_id', $subEntityId);
            });
        }

        return $query->paginate($perPage);
    }

    protected function getSuperEntityModel(string $superEntityId): string
    {
        return $this->superEntityService->getModelForId($superEntityId);
    }

    public function resolvePerPage(mixed $perPage): int
    {
        if ($perPage === null || $perPage === '') {
            return 10;
        }

        return max(1, min(100, (int) $perPage));
    }

    protected function getMappedRecords($page, $perPage, $type, $branchId = null): array
    {
        $withUserProfissionalCount = fn ($query) => $query->withCount('userProfissional');

        $relations = [
            'users.companyUserCompanies',
            'bankAccount',
            'jobOffer',
            'employmentContract',
            'userSalary',
            'userAbout',
            'contactInfo',
            'qualifications.academicQualification',
            'userExperiences',
            'userEducationalCourses',
            'professionalCertificates',
            'userPrivileges.typePrivilege',
            'userRelatives',
            'contractualRelationships',
            // Also read by CompanyUserPresenter for every row.
            'users.additionalAttendanceConstraints',
            'media',
            'companies.media',
            'country',
            'currency',
            'timeZone',
            'language',
            'userProfessionalData.branch',
            'userProfessionalData.management',
            'userProfessionalData.department',
            'userProfessionalData.attendanceConstraint',
            // Job title/type presenters print user_count for the title and its type;
            // count them in bulk instead of once per row. The type's own list of job
            // titles is not loaded: see withoutJobTitleLists().
            'userProfessionalData.jobTitle' => $withUserProfissionalCount,
            'userProfessionalData.jobTitle.jobType' => $withUserProfissionalCount,
            'userProfessionalData.jobType' => $withUserProfissionalCount,
        ];

        if ((int) $type === CompanyUserRole::EMPLOYEE->value) {
            $relations[] = 'users.userProfessionalData.attendanceConstraint';
        }

        $records = $this->companyUserRepository->withRelationsFilterByType(
            $relations,
            $page,
            $perPage,
            $type,
            null,
            $branchId
        );

        $this->preloadProfessionalDataUsers($records['data']);
        $this->preloadHierarchies($records['data']);
        $this->withoutJobTitleLists($records['data']);

        return $records;
    }

    /**
     * UserProfessionalDataPresenter reads userProfessionalData->user->roles for every
     * row. That relation depends on the row's company_id, so it cannot be eager-loaded;
     * resolve it from the already-loaded users and load all their roles in one query.
     * Clones keep the roles off the users that are serialized elsewhere in the row.
     */
    private function preloadProfessionalDataUsers(iterable $companyUsers): void
    {
        $users = new Collection();

        foreach ($companyUsers as $companyUser) {
            $professionalData = $companyUser->userProfessionalData;
            if (! $professionalData || $professionalData->relationLoaded('user')) {
                continue;
            }

            $user = $companyUser->users->first(
                fn (User $user): bool => (string) $user->company_id === (string) $professionalData->company_id
            );
            $user = $user ? clone $user : null;

            $professionalData->setRelation('user', $user);
            if ($user) {
                $users->push($user);
            }
        }

        $users->load('roles');
    }

    /**
     * JobTypePresenter prints every job title of the type with its user count. On
     * this list that was the same ~50 titles presented twice per row (job_type and
     * job_title.job_type) and then dropped by the controller, since the table does
     * not read them. Give the types an empty list so nothing is loaded or presented.
     */
    private function withoutJobTitleLists(iterable $companyUsers): void
    {
        foreach ($companyUsers as $companyUser) {
            $professionalData = $companyUser->userProfessionalData;
            foreach ([$professionalData?->jobType, $professionalData?->jobTitle?->jobType] as $jobType) {
                $jobType?->setRelation('jobTitles', new Collection());
            }
        }
    }

    /**
     * Every row prints its branch, management and department through
     * ManagementHierarchyPresenter, which reads the address, the users who can access
     * it, the branch's user count and the cached tree counts. Load those once for the
     * distinct hierarchies on the page instead of on first use per instance.
     */
    private function preloadHierarchies(iterable $companyUsers): void
    {
        $hierarchies = new Collection();
        foreach ($companyUsers as $companyUser) {
            $professionalData = $companyUser->userProfessionalData;
            foreach (['branch', 'management', 'department'] as $relation) {
                $hierarchy = $professionalData?->getRelationValue($relation);
                if ($hierarchy instanceof ManagementHierarchy) {
                    $hierarchies->put(spl_object_id($hierarchy), $hierarchy);
                }
            }
        }

        if ($hierarchies->isEmpty()) {
            return;
        }

        $hierarchies = $hierarchies->values();
        $hierarchies->loadMissing(['address.country', 'address.state', 'address.city', 'usersCanAccess']);

        // Branch user_count only (no user rows): what usersByBranch->count() gave, i.e.
        // professional data rows with branch_id = hierarchy id in the hierarchy's company.
        $userCounts = UserProfessionalData::query()
            ->whereIn('branch_id', $hierarchies->pluck('id')->unique()->map(fn ($id) => (string) $id)->all())
            ->whereIn('company_id', $hierarchies->pluck('company_id')->unique()->filter()->values()->all())
            ->groupBy('branch_id', 'company_id')
            ->selectRaw('branch_id, company_id, count(*) as aggregate')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [$row->branch_id.'|'.$row->company_id => (int) $row->aggregate]);

        $cacheKeys = $hierarchies->map(fn (ManagementHierarchy $h) => $h->getHierarchyCountsCacheKey())->unique()->values()->all();
        $cachedCounts = Cache::many($cacheKeys);

        foreach ($hierarchies as $hierarchy) {
            $hierarchy->preloadedUserCount = $userCounts[$hierarchy->id.'|'.$hierarchy->company_id] ?? 0;
            $hierarchy->preloadedHierarchyCounts = $cachedCounts[$hierarchy->getHierarchyCountsCacheKey()]
                ?? $hierarchy->cacheHierarchyCounts();
        }
    }

    public function attachAttendanceToEmployeeRows(iterable $records, array $presentedRows, string $attendanceDate): array
    {
        $companyUsers = collect($records)->values();
        $tenantUsersByCompanyUserId = $companyUsers
            ->mapWithKeys(function (CompanyUser $companyUser): array {
                $user = $this->resolveTenantUser($companyUser);

                return [(string) $companyUser->id => $user];
            });

        $attendanceByCompanyUserId = $this->employeeAttendanceStatusService->buildRequiredHolidayStatusesForUsersByKey(
            $tenantUsersByCompanyUserId,
            $attendanceDate
        );

        return collect($presentedRows)
            ->map(function (array $row) use ($attendanceByCompanyUserId): array {
                return array_merge(
                    $row,
                    $attendanceByCompanyUserId->get((string) ($row['id'] ?? ''), [])
                );
            })
            ->values()
            ->all();
    }

    /**
     * @param  array{date_from?: string|null, date_to?: string|null}  $dates
     */
    public function setAttendanceStatusForCompanyUser(string $companyUserId, string $status, array $dates = []): array
    {
        $companyUser = CompanyUser::query()
            ->with(['users.userProfessionalData.attendanceConstraint'])
            ->findOrFail($companyUserId);

        $user = $this->resolveTenantUser($companyUser);

        if (! $user) {
            abort(404, 'Tenant user not found for company user.');
        }

        return $this->employeeAttendanceStatusService->setRequiredHolidayStatus($user, $status, $dates);
    }

    private function resolveTenantUser(CompanyUser $companyUser): ?User
    {
        $tenantId = tenant('id') ?: auth()->user()?->company_id;

        if ($tenantId !== null && $tenantId !== '') {
            $tenantUser = $companyUser->users
                ->first(fn (User $user): bool => (string) $user->company_id === (string) $tenantId);

            if ($tenantUser) {
                return $tenantUser;
            }

            return null;
        }

        return $companyUser->users->first();
    }

    public function getWidgetsData(string $subEntityId, string $registrationFormId): array
    {
        $registrationForm = $this->registrationFormCRUDService->getById($registrationFormId);

        if (in_array($registrationForm->company_user_role_map, $this->mappedRegistrationForms)) {
            return $this->getMappedRecordsWidgets($registrationForm->company_user_role_map);
        }

        // get sub_entity
        $sub_entity = $this->subEntityCRUDService->get(Uuid::fromString($subEntityId));
        // get super entity model
        $model = $this->getSuperEntityModel($sub_entity->super_entity);

        return $this->getCustomEntityWidgets($model, $registrationFormId);
    }

    protected function getMappedRecordsWidgets($type): array
    {
        // Get filtered query using same logic as the original method but without pagination
        $query = $this->companyUserRepository->getModel();

        if (method_exists($query, 'scopeFilter')) {
            $query = $query->filter(request()->all());
        }

        $query = $query->when($type != null, function ($query) use ($type) {
            $query->whereHas('users.companyUserCompanies', function ($query) use ($type) {
                $query->where('role', $type);
            });
        })->when(request()->has('sub_entity_id'), function ($query) {
            $query->whereHas('users.companyUserCompanies', function ($query) {
                $query->where('sub_entity_id', request()->sub_entity_id);
            });
        })
            // Only count users who have roles (user relationship exists)
            ->whereHas('users', function ($query) {
                $query->whereNotNull('id');
            });

        $activeStatus = (string) CompanyUserStatus::ACTIVE->value;   // "1"
        $inactiveStatus = (string) CompanyUserStatus::INACTIVE->value; // "0"
        $roleStr = (string) $type;

        // Get current period data
        $totalRecords = $query->count();
        $activeRecords = (clone $query)->whereHas('users.companyUserCompanies', function ($q) use ($roleStr, $activeStatus) {
            $q->where('role', $roleStr)->where('status', $activeStatus);
        })->count();
        $suspendedRecords = (clone $query)->whereHas('users.companyUserCompanies', function ($q) use ($roleStr, $inactiveStatus) {
            $q->where('role', $roleStr)->where('status', $inactiveStatus);
        })->count();

        // Get last month data for comparison
        $lastMonth = Carbon::now();
        $recordsAddedLastMonth = (clone $query)->whereDate('created_at', '>=', Carbon::now()->startOfMonth())
            ->whereDate('created_at', '<=', Carbon::now()->endOfMonth())
            ->count();

        // Get previous month data for percentage calculation
        $prevMonth = Carbon::now()->subMonth();
        $totalRecordsPrevMonth = (clone $query)->where('created_at', '<=', $prevMonth->endOfMonth())->count();
        $activeRecordsPrevMonth = (clone $query)->whereHas('users.companyUserCompanies', function ($q) use ($roleStr, $activeStatus) {
            $q->where('role', $roleStr)->where('status', $activeStatus);
        })->where('created_at', '<=', $prevMonth->endOfMonth())->count();

        if (CompanyUserRole::BROKER->value == $type) {
            $typeLabel = __('brokers');
        } elseif (CompanyUserRole::EMPLOYEE->value == $type) {
            $typeLabel = __('employees');
        } else {
            $typeLabel = __('clients');
        }

        return [
            [
                'title' => __('total_count', ['type' => $typeLabel]),
                'total' => $totalRecords,
                'percentage' => 100,
            ],
            [
                'title' => __('added_last_month', ['type' => $typeLabel]),
                'total' => $recordsAddedLastMonth,
                'percentage' => $this->calculatePercentageChange($recordsAddedLastMonth, $totalRecords), // No comparison for this metric
                'start' => Carbon::now()->startOfMonth(),
                'end' => Carbon::now()->endOfMonth(),
            ],
            [
                'title' => __('active_records', ['type' => $typeLabel]),
                'total' => $activeRecords,
                'percentage' => $this->calculatePercentageChange($activeRecords, $totalRecords),
            ],
            [
                'title' => __('suspended_records', ['type' => $typeLabel]),
                'total' => $suspendedRecords,
                'percentage' => $this->calculatePercentageChange($suspendedRecords, $totalRecords), // Could add comparison if needed
            ],
        ];
    }

    protected function getCustomEntityWidgets(string $model, string $registrationFormId): array
    {
        $query = $model::where('registration_form_id', $registrationFormId);

        // Get current period data
        $totalRecords = $query->count();
        $activeRecords = (clone $query)->where('status', 1)->count();
        $suspendedRecords = (clone $query)->where('status', -1)->count();

        // Get last month data
        $lastMonth = Carbon::now();
        $recordsAddedLastMonth = (clone $query)->where('created_at', '>=', $lastMonth->startOfMonth())
            ->where('created_at', '<=', $lastMonth->endOfMonth())
            ->count();

        // Get previous month data for percentage calculation
        $prevMonth = Carbon::now()->subMonth();
        $totalRecordsPrevMonth = (clone $query)->where('created_at', '<=', $prevMonth->endOfMonth())->count();
        $activeRecordsPrevMonth = (clone $query)->where('status', 1)
            ->where('created_at', '<=', $prevMonth->endOfMonth())
            ->count();

        return [
            'total_records' => [
                'count' => $totalRecords,
                'percentage_change' => $this->calculatePercentageChange($totalRecords, $totalRecordsPrevMonth),
            ],
            'records_added_last_month' => [
                'count' => $recordsAddedLastMonth,
                'percentage_change' => $this->calculatePercentageChange($recordsAddedLastMonth, $totalRecords),
            ],
            'active_records' => [
                'count' => $activeRecords,
                'percentage_change' => $this->calculatePercentageChange($activeRecords, $totalRecords),
            ],
            'suspended_records' => [
                'count' => $suspendedRecords,
                'percentage_change' => 0,
            ],
        ];
    }

    protected function calculatePercentageChange(int $current, int $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round(($current / $previous) * 100, 2);
    }

    /**
     * Get records for export without pagination
     */
    public function getForExport(array $filters): Collection
    {
        $subEntityId = $filters['sub_entity_id'];
        $registrationFormId = $filters['registration_form_id'];
        $branchId = $filters['branch_id'] ?? null;
        $ids = $filters['ids'] ?? null;

        $registrationForm = $this->registrationFormCRUDService->getById($registrationFormId);

        if (in_array($registrationForm->company_user_role_map, $this->mappedRegistrationForms)) {
            return $this->getMappedRecordsForExport($registrationForm->company_user_role_map, $branchId, $ids);
        }

        // Get sub_entity
        $sub_entity = $this->subEntityCRUDService->get(Uuid::fromString($subEntityId));
        // Get super entity model
        $model = $this->getSuperEntityModel($sub_entity->super_entity);
        $query = $model::query();

        if ($model === User::class) {
            $query->whereHas('companyUserCompanies', function ($q) use ($registrationForm, $subEntityId) {
                $q->where('role', $registrationForm->company_user_role_map)
                    ->where('sub_entity_id', $subEntityId);
            });

            // Load relationships for export
            //            $query->with(['companyUserCompanies.branch']);
        }

        // Apply ID filter if provided
        if ($ids && is_array($ids)) {
            $query->whereIn('id', $ids);
        }

        return $query->get();
    }

    /**
     * Get mapped records for export without pagination
     */
    protected function getMappedRecordsForExport(int $type, ?string $branchId = null, ?array $ids = null): Collection
    {
        $query = $this->companyUserRepository->getModel();

        if (method_exists($query, 'scopeFilter')) {
            $query = $query->filter(request()->all());
        }

        $query = $query->when($type != null, function ($query) use ($type) {
            $query->whereHas('users.companyUserCompanies', function ($query) use ($type) {
                $query->where('role', $type);
            });
        });

        // Apply branch filter if provided
        if ($branchId) {
            $query->whereHas('users.companyUserCompanies', function ($query) use ($branchId) {
                $query->where('branch_id', $branchId);
            });
        }

        // Apply ID filter if provided
        if ($ids && is_array($ids)) {
            $query->whereIn('id', $ids);
        }

        // Load relationships for export
        $query->with(['companies']);

        return $query->get();
    }
}
