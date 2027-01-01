<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Modules\Assistant\Contracts\Tool;
use Modules\Assistant\DTO\ToolResult;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Words;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\RoleAndPermission\Models\Permission as PermissionModel;
use Modules\SubEntity\Models\SubEntity;
use Modules\User\Models\User;

class SearchEmployeesTool implements Tool
{
    public function __construct(private readonly EmployeeScope $employees) {}

    public function name(): string
    {
        return 'search_employees';
    }

    public function description(): string
    {
        return 'يبحث في موظفي الشركة ويرجع عددهم وأسماءهم. استخدمه لأي سؤال عن موظف أو عن عدد الموظفين.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'اسم الموظف أو جزء منه'],
                'branch' => ['type' => 'string', 'description' => 'اسم الفرع أو جزء منه'],
                'job_title' => ['type' => 'string', 'description' => 'المسمى الوظيفي أو جزء منه'],
                'status' => ['type' => 'string', 'enum' => ['active', 'inactive'], 'description' => 'لا ترسله إلا لو المستخدم طلب النشطين أو الموقوفين'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'job_title' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ];
    }

    public function permissions(): array
    {
        // The dashboard opens an employees screen with the permission of its sidebar section
        // ("DYNAMIC.{slug}_LIST"), or with the permission of the users list.
        $sections = SubEntity::query()
            ->whereHas('registrationForm', fn ($form) => $form->where('company_user_role_map', CompanyUserRole::EMPLOYEE->value))
            ->pluck('slug')
            ->filter()
            ->map(fn (string $slug) => "DYNAMIC.{$slug}_LIST");

        return [
            Permission::USER_LIST(),
            ...PermissionModel::query()->whereIn('key', $sections)->pluck('name')->all(),
        ];
    }

    public function fields(): array
    {
        return ['name' => true, 'job_title' => true, 'status' => false, 'branch' => false];
    }

    public function heading(array $arguments, ToolResult $result): string
    {
        return __('assistant.heading.employees', ['total' => $result->total]);
    }

    public function line(array $row): string
    {
        return Words::join([
            $row['name'], $row['job_title'], $row['branch'],
            $row['status'] === 'inactive' ? __('assistant.status.inactive') : null,
        ]);
    }

    public function run(array $arguments, Viewer $viewer): ToolResult
    {
        $query = $this->employees->query($viewer, $arguments);
        $total = $query->count();

        $rows = $query
            ->with([
                'userProfessionalData.jobTitle',
                'userProfessionalData.branch:id,name',
                'companyUserCompanies' => fn ($companies) => $this->employees->asEmployee($companies),
            ])
            ->orderBy('name')
            ->limit(config('assistant.max_rows'))
            ->get()
            ->map(fn (User $user) => [
                'name' => $user->name,
                'job_title' => $user->userProfessionalData?->jobTitle?->name,
                'branch' => $user->userProfessionalData?->branch?->name,
                'status' => (string) $user->companyUserCompanies->first()?->getRawOriginal('status') === '1' ? 'active' : 'inactive',
            ])
            ->all();

        return new ToolResult($total, $rows);
    }
}
