<?php

declare(strict_types=1);

namespace Modules\Assistant\Records\Groups;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Contact;
use Modules\Assistant\Tools\AddEmployeeTool;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\CompanyUser\Models\CompanyUserAddress;
use Modules\JobTitle\Models\JobTitle;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Modules\UserInfo\Contactinfo\Models\ContactInfo;

/** One person can be an employee, a client and a broker, so deleting one removes the role. */
class People
{
    private const STATUS = ['1' => 'active', '0' => 'inactive'];

    public function __construct(
        private readonly Lookups $lookups,
        private readonly EmployeeScope $employees,
        private readonly AddEmployeeTool $addEmployee,
    ) {}

    /** @return list<Record> */
    public function records(): array
    {
        return [$this->employee(), $this->broker(), $this->client()];
    }

    private function employee(): Record
    {
        $save = 'POST company-users/employees/{id}';
        $contact = 'PUT contactinfos/{id}';
        $job = 'POST user_professional_data';
        $jobOf = fn (string $column) => fn (User $user) => $user->userProfessionalData?->getAttribute($column);

        return new Record('employee', [
            'add' => 'POST company-users/employees',
            'edit' => $save,
            'delete' => 'DELETE company-users/users/{user_id}/specific-role',
        ], $this->employees->query(...), [
            Field::lookup('branch', $this->lookups->branches(), read: $jobOf('branch_id')),
            Field::choice('status', self::STATUS, read: $this->status(CompanyUserRole::EMPLOYEE))->through('PATCH company-users/employees/{id}/status'),
            ...array_map(fn (Field $field) => $field->through($contact), [
                ...self::contactFields(),
                Field::silent('landline_number', self::contactOf('landline_number')),
            ]),
            Field::text('job_code', read: $jobOf('job_code'))->through($job),
            Field::lookup('job_title', $this->lookups->own(JobTitle::class), read: $jobOf('job_title_id'))->through($job),
            Field::silent('job_type_id', $jobOf('job_type_id'), fn (array $params) => JobTitle::query()->whereKey($params['job_title_id'] ?? null)->value('job_type_id'))
                ->follows('job_title_id')->through($job),
            Field::silent('management_id', fn (User $user) => $user->userProfessionalData?->management()->where('type', 'management')->value('id'), fn (array $params) => ManagementHierarchy::query()
                ->where(['company_id' => tenant('id'), 'parent_id' => $params['branch_id'] ?? null, 'type' => 'management', 'is_main' => 1])->value('id'))
                ->follows('branch_id')->through($job),
            Field::silent('attendance_constraint_id', $jobOf('attendance_constraint_id'))->through($job),
            Field::silent('attendance_type', $jobOf('attendance_type'))->through($job),
            Field::silent('user_id', fn (User $user) => (string) $user->id)->through($job),
        ], detail: Lookups::aboutEmployee(...), permissions: [
            'edit' => fn () => $this->employees->permissions('UPDATE', Permission::USER_UPDATE()),
            'delete' => fn () => $this->employees->permissions('DELETE', Permission::USER_DELETE()),
            'PATCH company-users/employees/{id}/status' => $this->switching(CompanyUserRole::EMPLOYEE),
            $job => [Permission::PROFILE_EMPLOYMENT_INFO_UPDATE()],
        ], buttons: [
            ...array_fill_keys(['phone', 'email', 'other_phone'], [Permission::USER_PROFILE_CONTACT_UPDATE()]),
        ], alone: ['status'], sharedParams: ['status', 'branch_id'], deleteParams: ['role_id' => CompanyUserRole::EMPLOYEE->value], guard: $this->guardEmployee(...), adder: $this->addEmployee);
    }

    /** @return list<Field> of "PUT contactinfos/{id}", which wants the phone and the email in every request */
    public static function contactFields(): array
    {
        $codeOf = fn (string $param) => fn (array $params) => str_contains((string) ($params[$param] ?? ''), ' ') ? strtok($params[$param], ' ') : null;

        return [
            Field::phone(read: self::contactOf('phone', 'phone_code')),
            Field::silent('phone_code', default: $codeOf('phone'))->follows('phone'),
            Field::email(read: self::contactOf('email')),
            Field::phone('other_phone', self::contactOf('other_phone', 'code_other_phone')),
            Field::silent('code_other_phone', default: $codeOf('other_phone'))->follows('other_phone'),
        ];
    }

    private static function contactOf(string $column, ?string $code = null): Closure
    {
        return function (User $user) use ($column, $code) {
            $info = ContactInfo::query()->where(['global_id' => $user->global_company_user_id, 'company_id' => $user->company_id])->first();
            $info = $info?->getAttribute($column) === null && in_array($column, ['email', 'phone'], true) ? $user : $info;

            return $code === null ? $info?->getAttribute($column) : Contact::spaced($info?->getAttribute($column), ltrim((string) $info?->getAttribute($code), '+'));
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $changed
     */
    private function guardEmployee(string $action, ?Model $employee, array $params, array $changed, Viewer $viewer): ?string
    {
        /** @var User $employee */
        if ($employee->is_owner || (string) $employee->id === (string) $viewer->user->id) {
            throw new NotReady(__('assistant.employee.not_from_chat'));
        }
        if ($action === 'delete') {
            return __('assistant_records.warning.employee');
        }

        if (in_array('branch_id', $changed, true)) {
            $this->employees->assertTakesEmployees($params['branch_id'], $this->employees->branches($viewer)[$params['branch_id']], $viewer);
            $warnings[] = __('assistant.employee.leaves_department');
        }
        if (array_intersect(['phone', 'email'], $changed) !== []) {
            $warnings[] = __('assistant_records.warning.login');
        }

        return implode("\n", $warnings ?? []) ?: null;
    }

    private function broker(): Record
    {
        return $this->contact('broker', 'company-users/brokers', CompanyUserRole::BROKER, [
            Field::lookups('branches', $this->lookups->branches(), 'branch_ids', $this->branchIds(CompanyUserRole::BROKER)),
        ], fn (User $user) => $user->brokerDetail);
    }

    private function client(): Record
    {
        return $this->contact('client', 'company-users/clients', CompanyUserRole::CLIENT, [
            Field::lookups('branches', $this->lookups->branches(), 'branch_ids', $this->branchIds(CompanyUserRole::CLIENT)),
            Field::lookup('broker', $this->brokers(), read: fn (User $user) => $user->clientDetail?->broker_id),
        ], fn (User $user) => $user->clientDetail);
    }

    public function brokers(): Lookup
    {
        return new Lookup($this->having(CompanyUserRole::BROKER));
    }

    public function clients(): Lookup
    {
        return new Lookup($this->having(CompanyUserRole::CLIENT));
    }

    /**
     * Clients and brokers have the same screen. An individual: one that is a company needs steps in other screens.
     *
     * @param  list<Field>  $fields
     * @param  Closure  $detail  fn (User): what the company keeps about them
     */
    private function contact(string $type, string $path, CompanyUserRole $role, array $fields, Closure $detail): Record
    {
        $address = fn (string $column) => fn (User $user) => CompanyUserAddress::query()
            ->where('global_company_user_id', $user->global_company_user_id)->value($column);
        $ofCity = $this->lookups->ofCity(...);
        $permission = fn (string $action, string $usersPermission) => fn () => $this->employees->permissions($action, $usersPermission, $role);

        return new Record($type, Record::routes($path, 'POST'), $this->having($role), [
            Field::text('name')->onlyTo('add'),
            Field::phone()->onlyTo('add'),
            Field::email()->onlyTo('add'),
            ...$fields,
            Field::silent('type', fn (User $user) => $detail($user)?->type, 1),
            Field::text('registration_number', read: fn (User $user) => $detail($user)?->registration_number),
            Field::text('representative', 'company_representative_name', fn (User $user) => $detail($user)?->company_representative_name),
            Field::email('message_address')->onlyTo('edit'),
            Field::lookup('country', $this->lookups->countries(), default: fn () => tenant('country_id'), read: $address('country_id')),
            Field::lookup('city', $this->lookups->cities(), read: $address('city_id'))->follows('country_id'),
            Field::silent('state_id', $address('state_id'), $ofCity('state_id'))->follows('city_id'),
            Field::text('neighborhood', 'neighborhood_name', $address('neighborhood_name')),
            Field::text('street', 'street_name', $address('street_name')),
            Field::text('building_number', read: $address('building_number')),
            Field::text('postal_code', read: $address('postal_code')),
            Field::phone('other_phone', $address('additional_phone'), 'additional_phone')->onlyTo('edit'),
            Field::silent('latitude', $address('latitude'), $ofCity('latitude'))->follows('city_id'),
            Field::silent('longitude', $address('longitude'), $ofCity('longitude'))->follows('city_id'),
            Field::choice('status', self::STATUS, read: $this->status($role))->through("PATCH {$path}/{id}/status"),
        ], permissions: [
            'add' => $permission('CREATE', Permission::USER_CREATE()),
            'edit' => $permission('UPDATE', Permission::USER_UPDATE()),
            'delete' => $permission('DELETE', Permission::USER_DELETE()),
            'list' => $permission('LIST', Permission::USER_LIST()),
            "PATCH {$path}/{id}/status" => $this->switching($role),
        ], alone: ['status']);
    }

    /** What the switch on the screen asks for, any of them. The route takes USER_UPDATE too, but the screen doesn't. */
    private function switching(CompanyUserRole $role): Closure
    {
        return fn () => $this->employees->permissions('ACTIVATE', Permission::SUB_ENTITY_UPDATE(), $role);
    }

    /** People who have this role in the viewer's company, and in the branches that the viewer may see. */
    private function having(CompanyUserRole $role): Closure
    {
        return fn (Viewer $viewer) => User::query()
            ->where('users.company_id', $viewer->user->company_id)
            ->whereHas('companyUserCompanies', fn ($companies) => $companies->where(['company_id' => tenant('id'), 'role' => (string) $role->value]))
            ->when($viewer->branchIds !== null, fn ($query) => $query
                ->whereHas('roleAndBranches', fn ($branches) => $branches->whereIn('management_hierarchy_id', $viewer->branchIds)));
    }

    private function status(CompanyUserRole $role): Closure
    {
        return fn (User $user) => $user->companyUserCompanies()
            ->where(['company_id' => tenant('id'), 'role' => (string) $role->value])->first()?->getRawOriginal('status');
    }

    private function branchIds(CompanyUserRole $role): Closure
    {
        return fn (User $user) => $user->managementHierarchies((string) $role->value)->get()->modelKeys();
    }
}
