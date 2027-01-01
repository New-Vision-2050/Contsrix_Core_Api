<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Words;
use Modules\CompanyUser\DTO\Employee\UpdateEmployeeDTO;
use Modules\CompanyUser\Services\Employee\EmployeeCRUDService;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;

class UpdateEmployeeTool implements WriteTool
{
    public function __construct(
        private readonly EmployeeScope $employees,
        private readonly EmployeeCRUDService $service,
    ) {}

    public function name(): string
    {
        return 'update_employee';
    }

    public function description(): string
    {
        return 'يجهز تعديل موظف موجود: نقله لفرع آخر، أو تفعيله أو إيقافه. باقي بياناته تتعدل من شاشته.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'employee_name' => ['type' => 'string', 'description' => 'اسم الموظف'],
                'branch' => ['type' => 'string', 'description' => 'الفرع الجديد من غير كلمة فرع، لو المطلوب نقله'],
                'status' => ['type' => 'string', 'enum' => ['active', 'inactive'], 'description' => 'لو المطلوب تفعيله أو إيقافه'],
            ],
            'required' => ['employee_name'],
        ];
    }

    public function rules(): array
    {
        return [
            'employee_name' => ['required', 'string', 'max:100'],
            'branch' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
        ];
    }

    public function permissions(): ?array
    {
        return $this->employees->permissions('UPDATE', Permission::USER_UPDATE());
    }

    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal
    {
        $employee = $this->find($arguments['employee_name'], $viewer);
        if ($employee->is_owner || (string) $employee->id === (string) $viewer->user->id) {
            throw new NotReady(__('assistant.employee.not_from_chat'));
        }

        $status = $this->employees->statusOf($employee);
        $branch = $employee->userProfessionalData?->branch;
        $needs = [];
        $branches = $this->employees->branches($viewer);
        $newBranchId = filled($arguments['branch'] ?? null)
            ? Picker::pick($branches, $arguments['branch'], __('assistant.field.branch'), $needs)
            : null;
        if ($needs !== []) {
            throw NotReady::needs($needs);
        }

        $movesTo = (string) $newBranchId === (string) $branch?->id ? null : $newBranchId;
        $newStatus = ($arguments['status'] ?? $status) === $status ? null : $arguments['status'];
        if ($movesTo === null && $newStatus === null) {
            throw new NotReady(__('assistant.employee.'.($newBranchId === null && ! isset($arguments['status']) ? 'what_to_change' : 'already_so')));
        }
        if ($movesTo !== null) {
            $this->employees->assertTakesEmployees($movesTo, $branches[$movesTo], $viewer);
        }

        return new Proposal(array_values(array_filter([
            ['label' => __('assistant.field.employee'), 'value' => $this->describe($employee)],
            $movesTo === null ? null : [
                'label' => __('assistant.field.branch'), 'value' => $branches[$movesTo], 'before' => (string) $branch?->name,
            ],
            $newStatus === null ? null : [
                'label' => __('assistant.field.status'),
                'value' => __("assistant.status.{$newStatus}"),
                'before' => __("assistant.status.{$status}"),
            ],
        ])), [
            'user_id' => (string) $employee->id,
            'from' => ['branch_id' => $branch?->id, 'status' => $status],
            'branch_id' => $movesTo,
            'status' => $newStatus ?? $status,
        ], $movesTo === null ? null : __('assistant.employee.leaves_department'));
    }

    public function execute(array $payload, Viewer $viewer): string
    {
        $status = $payload['status'] === 'active' ? 1 : 0;

        $payload['branch_id'] === null
            ? $this->service->changeStatus($payload['user_id'], $status)
            : $this->service->update(new UpdateEmployeeDTO($payload['user_id'], $status, (int) $payload['branch_id']));

        return __('assistant.employee.updated');
    }

    private function find(string $name, Viewer $viewer): User
    {
        $found = $this->employees->query($viewer, ['name' => $name])
            ->with(['userProfessionalData.branch:id,name', 'userProfessionalData.jobTitle', ...$this->employees->withCompanyRow()])
            ->orderBy('name')
            ->limit(10)
            ->get();
        $exact = $found->filter(fn (User $user) => Words::plain($user->name) === Words::plain($name));

        return match (true) {
            $exact->count() === 1 => $exact->first(),
            $found->count() === 1 => $found->first(),
            $found->isEmpty() => throw new NotReady(__('assistant.employee.not_found', ['name' => $name])),
            default => throw new NotReady(implode("\n", [
                __('assistant.employee.which'), ...$found->map($this->describe(...))->all(),
            ])),
        };
    }

    private function describe(User $user): string
    {
        return Words::join([$user->name, $user->userProfessionalData?->jobTitle?->name, $user->userProfessionalData?->branch?->name]);
    }
}
