<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Modules\Advance\AdvancePolicy\Models\AdvancePolicy;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Support\Contact;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\JobTitle\Models\JobTitle;
use Modules\Leave\LeavePolicy\Models\LeavePolicy;
use Modules\Leave\LeavePolicyCategory\Models\LeavePolicyCategory;
use Modules\Leave\LeaveType\Models\LeaveType;
use Modules\Leave\PublicHoliday\Models\PublicHoliday;
use Modules\MedicalInsurance\Models\MedicalInsurance;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\JobType\Models\JobType;

class HumanResources
{
    private const STATUS = ['1' => 'active', '0' => 'inactive'];

    public function __construct(private readonly Lookups $lookups) {}

    /** @return list<Record> */
    public function records(): array
    {
        $ofCity = $this->lookups->ofCity(...);
        $ofCompany = fn (string $model) => fn (Viewer $viewer) => $model::query()->where('company_id', $viewer->user->company_id);

        return [
            new Record('job_type', Record::routes('job_types'), fn (Viewer $viewer) => JobType::query()->withoutGlobalScope('active')->where('company_id', $viewer->user->company_id), [
                Field::text('name'),
                Field::choice('status', self::STATUS, default: '1'),
            ], buttons: ['status' => [Permission::ORGANIZATION_JOB_TYPE_ACTIVATE()]]),
            new Record('job_title', Record::routes('job_titles'), fn (Viewer $viewer) => JobTitle::query()->withoutGlobalScope('active')->where('company_id', $viewer->user->company_id), [
                Field::text('name'),
                Field::lookup('job_type', $this->lookups->own(JobType::class)),
                Field::text('description'),
                Field::choice('status', self::STATUS)->through('PATCH job_titles/{id}/status'),
            ], buttons: ['status' => [Permission::ORGANIZATION_JOB_TITLE_ACTIVATE()]]),
            new Record('leave_type', Record::routes('leave-types'), $ofCompany(LeaveType::class), [
                Field::text('name'),
                Field::yesNo('paid', 'is_payed', default: false),
                Field::yesNo('deducts_balance', 'is_deduct_from_balance', default: false),
                Field::yesNo('requires_attachment', default: false),
            ]),
            new Record('leave_category', Record::routes('leave-policy-categories'), $ofCompany(LeavePolicyCategory::class), [Field::text('name')]),
            new Record('leave_policy', Record::routes('leave-policies'), $ofCompany(LeavePolicy::class), [
                Field::text('name'),
                Field::lookup('leave_type', $this->lookups->own(LeaveType::class))->onlyTo('add'),
                Field::lookup('leave_category', $this->lookups->own(LeavePolicyCategory::class)),
                Field::number('total_days'),
                Field::number('max_balance_days'),
                Field::number('min_notice_days'),
                Field::number('max_days'),
                Field::choice('day_calculation', ['work_day', 'calendar'], 'day_calculation_type'),
                Field::choice('entitlement', ['upfront', 'monthly'], 'entitlement_type'),
                Field::yesNo('rollover', 'is_rollover_allowed', default: false),
                Field::yesNo('exceed_balance', 'allow_exceed_balance', default: false),
                Field::silent('entitlement_start_from'),
                Field::silent('promotion_type'),
                Field::silent('promotion_duration_months'),
                Field::silent('rollover_duration_months'),
            ]),
            new Record('public_holiday', Record::routes('public-holidays'), fn (Viewer $viewer) => PublicHoliday::query()
                ->whereIn('branch_id', $this->lookups->branches()->names($viewer, [], null)->keys()), [
                    Field::text('name'),
                    Field::lookup('branch', $this->lookups->branches()),
                    Field::monthDay('from', 'date_start'),
                    // One day was named: it ends on that day.
                    Field::monthDay('to', 'date_end', fn (array $params, bool $isNew) => $isNew ? $params['date_start'] ?? null : null),
                ]),
            new Record('advance_policy', Record::routes('advance-policies'), $ofCompany(AdvancePolicy::class), [
                Field::text('name'),
                Field::number('max_amount'),
                Field::number('max_installments'),
                Field::number('max_active_advances'),
                Field::yesNo('requires_attachment', default: false),
            ]),
            new Record('medical_insurance', Record::routes('medical-insurances'), $ofCompany(MedicalInsurance::class), [
                Field::text('name'),
                Field::text('policy_number'),
                Field::text('provider'),
                Field::lookup('employee', $this->lookups->employees()),
                Field::date('start_date'),
                Field::date('end_date'),
                Field::number('value'),
                Field::number('individuals_count'),
                Field::choice('status', self::STATUS),
            ], permissions: [
                'list' => [Permission::MEDICAL_INSURANCE_LIST()],
                'add' => [Permission::MEDICAL_INSURANCE_CREATE()],
                'edit' => [Permission::MEDICAL_INSURANCE_UPDATE()],
                'delete' => [Permission::MEDICAL_INSURANCE_DELETE()],
            ]),
            new Record('branch', [
                'add' => 'POST management_hierarchies/create-branch',
                'edit' => 'POST management_hierarchies/update-branch/{id}',
                'delete' => 'DELETE management_hierarchies/{id}',
            ], $this->hierarchy('branch'), [
                Field::text('name'),
                Field::lookup('manager', $this->lookups->employees()),
                Field::phone(read: fn (ManagementHierarchy $branch) => Contact::spaced($branch->phone, $branch->phone_code)),
                Field::email(),
                Field::lookup('country', $this->lookups->countries(), default: fn () => tenant('country_id'), read: fn (ManagementHierarchy $branch) => $branch->address?->country_id),
                Field::lookup('city', $this->lookups->cities(), read: fn (ManagementHierarchy $branch) => $branch->address?->city_id)->follows('country_id'),
                Field::silent('state_id', fn (ManagementHierarchy $branch) => $branch->address?->state_id, $ofCity('state_id'))->follows('city_id'),
                Field::silent('latitude', default: $ofCity('latitude'))->follows('city_id'),
                Field::silent('longitude', default: $ofCity('longitude'))->follows('city_id'),
                Field::silent('parent_id', default: fn () => ManagementHierarchy::query()
                    ->where(['company_id' => tenant('id'), 'type' => 'branch'])->whereNull('parent_id')->value('id')),
            ], permissions: [
                'add' => [Permission::COMPANY_PROFILE_BRANCH_CREATE()],
                'list' => [Permission::COMPANY_PROFILE_BRANCH_LIST(), Permission::ORGANIZATION_BRANCH_VIEW()],
            ]),
            new Record('management', [
                'add' => 'POST management_hierarchies/create-management',
                'edit' => 'PUT management_hierarchies/update-management/{id}',
                'delete' => 'DELETE management_hierarchies/{id}',
            ], $this->hierarchy('management'), [
                Field::text('name'),
                Field::lookup('branch', $this->lookups->branches(), read: fn (ManagementHierarchy $management) => $management->detail?->branch_id),
                Field::text('description', read: fn (ManagementHierarchy $management) => $management->detail?->description),
                Field::lookup('manager', $this->lookups->employees()),
                Field::silent('is_active', default: 1),
                Field::silent('management_id', fn (ManagementHierarchy $management) => $management->parent_id, fn (array $params) => ManagementHierarchy::query()
                    ->where(['company_id' => tenant('id'), 'type' => 'management', 'is_main' => 1, 'parent_id' => $params['branch_id'] ?? null])->value('id'))->follows('branch_id'),
                Field::silent('reference_user_id', fn (ManagementHierarchy $management) => $management->detail?->reference_user_id),
                Field::silent('deputy_manager_ids', fn (ManagementHierarchy $management) => $management->deputyManagers()->get()->modelKeys()),
            ], permissions: ['add' => [Permission::ORGANIZATION_MANAGEMENT_CREATE()]], buttons: ['delete' => [Permission::ORGANIZATION_MANAGEMENT_DELETE()]]),
        ];
    }

    private function hierarchy(string $type): \Closure
    {
        return fn (Viewer $viewer) => ManagementHierarchy::query()
            ->where(['company_id' => $viewer->user->company_id, 'type' => $type, ...($type === 'management' ? ['is_main' => 0] : [])])
            ->when($viewer->branchIds !== null && $type === 'branch', fn ($query) => $query->whereIn('id', $viewer->branchIds));
    }
}
