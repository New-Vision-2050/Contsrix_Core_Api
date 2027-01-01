<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Modules\Assistant\Records\Field;
use Modules\Assistant\Records\Groups\People;
use Modules\Assistant\Records\Lookup;
use Modules\Assistant\Records\Lookups;
use Modules\Assistant\Records\Record;
use Modules\Assistant\Support\Words;
use Modules\Country\Models\Country;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\Shared\AcademicQualification\Models\AcademicQualification;
use Modules\Shared\AcademicSpecialization\Models\AcademicSpecialization;
use Modules\Shared\Bank\Models\Bank;
use Modules\Shared\BankTypeAccount\Models\BankTypeAccount;
use Modules\Shared\Currency\Models\Currency;
use Modules\Shared\MaritalStatus\Models\MaritalStatus;
use Modules\Shared\NatureWork\Models\NatureWork;
use Modules\Shared\Period\Models\Period;
use Modules\Shared\ProfessionalBodie\Models\ProfessionalBodie;
use Modules\Shared\TimeUnit\Models\TimeUnit;
use Modules\Shared\University\Models\University;
use Modules\User\Models\User;
use Modules\UserInfo\BankAccount\Models\BankAccount;
use Modules\UserInfo\Contactinfo\Models\ContactInfo;
use Modules\UserInfo\EmploymentContract\Models\EmploymentContract;
use Modules\UserInfo\ProfessionalCertificate\Models\ProfessionalCertificate;
use Modules\UserInfo\Qualification\Models\Qualification;
use Modules\UserInfo\UserAbout\Models\UserAbout;
use Modules\UserInfo\UserEducationalCourse\Models\UserEducationalCourse;
use Modules\UserInfo\UserExperience\Models\UserExperience;
use Modules\UserInfo\UserRelative\Models\UserRelative;
use Modules\UserInfo\UserSalary\Models\UserSalary;

/** What can be filled in an employee's profile, each part with the permission and the route of its own screen. */
class Sections
{
    /** @var array<string, Section> */
    private array $all;

    public function __construct(private readonly Lookups $lookups)
    {
        $this->all = collect([
            new Section('personal', $this->personal(...), Permission::PROFILE_PERSONAL_INFO_UPDATE()),
            new Section('identity', $this->document('identity'), Permission::USER_PROFILE_IDENTITY_UPDATE()),
            new Section('passport', $this->document('passport'), Permission::PROFILE_PASSPORT_INFO_UPDATE()),
            new Section('border_number', $this->document('border_number'), Permission::PROFILE_BORDER_NUMBER_UPDATE()),
            new Section('work_permit', $this->document('work_permit'), Permission::PROFILE_WORK_LICENSE_UPDATE()),
            new Section('contact', $this->contact(...), Permission::PROFILE_CONTACT_INFO_UPDATE()),
            new Section('address', $this->address(...), Permission::PROFILE_ADDRESS_INFO_UPDATE()),
            new Section('social', $this->social(...), Permission::PROFILE_SOCIAL_MEDIA_UPDATE()),
            new Section('about', $this->about(...), Permission::PROFILE_ABOUT_ME_UPDATE()),
            new Section('contract', $this->contract(...), Permission::PROFILE_CONTRACT_WORK_UPDATE(), isOwn: false),
            new Section('salary', $this->salary(...), Permission::PROFILE_SALARY_INFO_UPDATE(), isOwn: false),
            new Section('bank', $this->bank(...), Permission::PROFILE_BANK_INFO_CREATE(),
                isThere: $this->sameIn(BankAccount::class, ['iban'])),
            new Section('qualification', $this->qualification(...), Permission::PROFILE_QUALIFICATION_CREATE(),
                isThere: $this->sameIn(Qualification::class, ['academic_qualification_id', 'academic_specialization_id'])),
            new Section('experience', $this->experience(...), Permission::PROFILE_EXPERIENCE_CREATE(),
                isThere: $this->sameIn(UserExperience::class, ['company_name', 'job_name'])),
            new Section('course', $this->course(...), Permission::PROFILE_COURSES_CREATE(),
                isThere: $this->sameIn(UserEducationalCourse::class, ['name'])),
            new Section('certificate', $this->certificate(...), Permission::PROFILE_CERTIFICATES_CREATE(),
                isThere: $this->sameIn(ProfessionalCertificate::class, ['accreditation_name', 'accreditation_number'])),
            new Section('relative', $this->relative(...), Permission::PROFILE_MARITAL_STATUS_CREATE(),
                isThere: $this->sameIn(UserRelative::class, ['name'])),
        ])->keyBy(fn (Section $section) => $section->key)->all();
    }

    /** @return array<string, Section> */
    public function all(): array
    {
        return $this->all;
    }

    private function personal(): Record
    {
        $of = fn (string $column) => fn (User $user) => $user->companyUser?->getAttribute($column);

        return $this->edit('personal', 'PUT company-users/data-info/{id}', [
            Field::text('name'),
            Field::text('nickname', read: $of('nickname')),
            // The route wants these two in every request, also when they are empty.
            Field::choice('sex', ['male' => 'man', 'female' => 'woman'], 'gender', '', $of('gender')),
            Field::silent('is_default', $of('is_default'), 0),
            Field::date('birth_date', 'birthdate_gregorian', read: $of('birthdate_gregorian')),
            Field::silent('birthdate_hijri', $of('birthdate_hijri'), fn (array $params) => Values::hijri($params['birthdate_gregorian'] ?? null))
                ->follows('birthdate_gregorian'),
            Field::lookup('nationality', $this->lookups->countries(), 'country_id', read: $of('country_id')),
        ]);
    }

    /** A number with its dates. The route saves only what it is sent, and drops the scans it is not told about. */
    private function document(string $key): Closure
    {
        $of = fn (string $column) => fn (User $user) => $user->companyUser?->getAttribute($column);

        return fn () => $this->edit($key, 'POST company-users/identity-data/{id}', [
            Field::text('number', $key, $of($key)),
            Field::date('start_date', "{$key}_start_date", read: $of("{$key}_start_date")),
            Field::date('end_date', "{$key}_end_date", read: $of("{$key}_end_date")),
            Field::silent("file_{$key}", fn (User $user) => $user->companyUser?->getMedia("file_{$key}")
                ->map(fn (Model $file) => ['id' => $file->getKey()])->all() ?: null),
        ]);
    }

    private function contact(): Record
    {
        return $this->edit('contact', 'PUT contactinfos/{id}', [
            ...People::contactFields(),
            Field::text('landline', 'landline_number', $this->contactInfo('landline_number')),
        ]);
    }

    private function address(): Record
    {
        return $this->edit('address', 'PUT contactinfos/address/{id}', [
            Field::text('address', read: $this->contactInfo('address')),
            Field::text('postal_code', read: $this->contactInfo('postal_code')),
        ]);
    }

    private function contactInfo(string $column): Closure
    {
        return fn (User $user) => $this->of($user, ContactInfo::class)->value($column);
    }

    private function social(): Record
    {
        return $this->edit('social', 'PUT socials/{id}', array_map(
            fn (string $network) => Field::text($network, read: fn (User $user) => $user->companyUser?->getAttribute($network) ?: null),
            ['whatsapp', 'facebook', 'telegram', 'instagram', 'snapchat', 'linkedin'],
        ));
    }

    private function about(): Record
    {
        return $this->edit('about', 'POST user_abouts', [
            Field::text('about', 'about_me', fn (User $user) => $this->of($user, UserAbout::class)->value('about_me')),
            $this->userId(),
        ]);
    }

    private function contract(): Record
    {
        $of = fn (string $column) => fn (User $user) => $this->of($user, EmploymentContract::class)->first()?->getAttribute($column);
        $units = $this->lookups->shared(TimeUnit::class);

        return $this->edit('contract', 'POST employment_contracts', [
            Field::text('contract_number', read: $of('contract_number')),
            Field::date('start_date', read: $of('start_date')),
            Field::date('commencement_date', read: $of('commencement_date')),
            ...collect(['contract_duration', 'notice_period', 'probation_period'])->flatMap(fn (string $length) => [
                Field::text($length, read: $of($length)),
                Field::lookup("{$length}_unit", $units, "{$length}_unit", read: $of("{$length}_unit")),
            ])->all(),
            Field::lookup('nature_work', $this->lookups->shared(NatureWork::class), read: $of('nature_work_id')),
            Field::number('working_hours', read: $of('working_hours')),
            Field::number('annual_leave', read: $of('annual_leave')),
            ...array_map(fn (string $param) => Field::silent($param, $of($param)),
                ['type_working_hour_id', 'latitude', 'longitude', 'right_terminate_id', 'leave_category_id']),
            $this->userId(),
        ]);
    }

    private function salary(): Record
    {
        $of = fn (string $column) => fn (User $user) => $this->of($user, UserSalary::class)->value($column);

        return $this->edit('salary', 'POST user_salaries', [
            Field::text('salary', read: fn (User $user) => Values::amount($of('salary')($user))),
            Field::lookup('salary_period', $this->lookups->shared(Period::class), 'period_id',
                fn () => Period::query()->get()->first(fn (Period $period) => $period->name === 'شهري' || $period->name === 'Monthly')?->id, $of('period_id')),
            Field::silent('salary_type_code', $of('salary_type_code'), 'constant'),
            Field::silent('description', $of('description')),
            Field::silent('hour_rate', fn (User $user) => Values::amount($of('hour_rate')($user)), $this->hourRate(...))->follows('salary'),
            $this->userId(),
        ]);
    }

    /**
     * The screen works it out from the hours per week in the contract.
     *
     * @param  array<string, mixed>  $params
     */
    private function hourRate(array $params): ?string
    {
        $hours = (float) EmploymentContract::query()->where('company_id', tenant('id'))
            ->where('global_id', User::query()->whereKey($params['user_id'] ?? null)->value('global_company_user_id'))->value('working_hours');
        $period = Words::plain((string) Period::query()->whereKey($params['period_id'] ?? null)->first()?->name);
        $total = $hours * match (true) {
            str_contains($period, 'يومي'), str_contains($period, 'daily') => 4 / 30,
            str_contains($period, 'شهري'), str_contains($period, 'monthly') => 4,
            str_contains($period, 'سنوي'), str_contains($period, 'yearly') => 48,
            default => 0,
        };

        return $total > 0 && is_numeric($params['salary'] ?? null) ? number_format((float) $params['salary'] / $total, 2, '.', '') : null;
    }

    private function bank(User $employee): Record
    {
        return $this->add('bank', 'POST bank_accounts', $employee, [
            Field::lookup('bank', new Lookup(fn () => Bank::query()->orderByRaw('country_id = ? desc', [(string) tenant('country_id')]))),
            Field::text('iban')->needed(),
            Field::text('account_number', default: fn (array $params) => substr((string) ($params['iban'] ?? ''), 4)),
            Field::text('account_holder', 'user_name', default: $employee->name),
            Field::text('swift', 'swift_bic'),
            Field::lookup('currency', $this->lookups->shared(Currency::class), default: fn (array $params) => $this->currencyOf($params['bank_id'] ?? null)),
            Field::lookup('account_type', $this->lookups->shared(BankTypeAccount::class), 'type_id', fn () => BankTypeAccount::query()->where('code', 'default')->value('id')),
            Field::silent('country_id', default: fn (array $params) => (string) Bank::query()->whereKey($params['bank_id'] ?? null)->value('country_id') ?: null),
        ]);
    }

    private function currencyOf(?string $bankId): ?string
    {
        $code = Country::query()->whereKey(Bank::query()->whereKey($bankId)->value('country_id'))->value('currency');

        return $code === null ? null : Currency::query()->where('short_name', $code)->value('id');
    }

    private function qualification(User $employee): Record
    {
        return $this->add('qualification', 'POST qualifications', $employee, [
            Field::lookup('degree', $this->lookups->shared(AcademicQualification::class), 'academic_qualification_id'),
            Field::lookup('specialization', $this->lookups->shared(AcademicSpecialization::class), 'academic_specialization_id'),
            Field::lookup('university', $this->lookups->shared(University::class)),
            Field::silent('country_id', default: fn (array $params) => (string) University::query()->whereKey($params['university_id'] ?? null)->value('country_id') ?: null),
            Field::number('grade', param: 'study_rate'),
            Field::date('graduation_date'),
        ]);
    }

    private function experience(User $employee): Record
    {
        return $this->add('experience', 'POST user_experiences', $employee, [
            Field::text('job_name'),
            Field::text('company_name'),
            Field::date('from', 'training_from'),
            Field::date('to', 'training_to'),
            // The screen always asks for it.
            Field::text('about_job', 'about', default: fn (array $params) => $params['job_name'] ?? null),
        ]);
    }

    private function course(User $employee): Record
    {
        return $this->add('course', 'POST user_educational_courses', $employee, [
            Field::text('name')->needed(),
            Field::text('institute'),
            Field::text('certificate'),
            Field::date('date_obtain'),
            Field::date('date_end'),
        ]);
    }

    private function certificate(User $employee): Record
    {
        return $this->add('certificate', 'POST professional_certificates', $employee, [
            Field::text('name', 'accreditation_name')->needed(),
            Field::text('number', 'accreditation_number'),
            Field::lookup('professional_body', $this->lookups->shared(ProfessionalBodie::class), 'professional_bodie_id'),
            Field::date('date_obtain'),
            Field::date('date_end'),
        ]);
    }

    private function relative(User $employee): Record
    {
        return $this->add('relative', 'POST user_relatives', $employee, [
            Field::lookup('marital_status', $this->lookups->shared(MaritalStatus::class),
                default: fn () => MaritalStatus::query()->where('type', 'married')->value('id')),
            Field::text('name'),
            Field::text('relationship'),
            Field::phone(),
        ]);
    }

    /** @param  list<Field>  $fields */
    private function edit(string $key, string $endpoint, array $fields): Record
    {
        return new Record("profile_{$key}", ['edit' => $endpoint], fn () => User::query(), $fields);
    }

    /** @param  list<Field>  $fields */
    private function add(string $key, string $endpoint, User $employee, array $fields): Record
    {
        return new Record("profile_{$key}", ['add' => $endpoint], fn () => User::query(), [
            ...$fields,
            Field::silent('user_id', default: (string) $employee->id),
        ]);
    }

    private function userId(): Field
    {
        return Field::silent('user_id', fn (User $user) => (string) $user->id);
    }

    /** @param  class-string<Model>  $model */
    private function of(User $user, string $model)
    {
        return $model::query()->where(['global_id' => $user->global_company_user_id, 'company_id' => $user->company_id]);
    }

    /**
     * Reading the same file twice may not add everything twice.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $columns
     */
    private function sameIn(string $model, array $columns): Closure
    {
        $plain = fn (mixed $value) => preg_replace('/[\s\-]+/u', '', Words::plain((string) $value));

        return fn (User $user, array $params) => $this->of($user, $model)->get($columns)->contains(
            fn (Model $entry) => collect($columns)->every(fn (string $column) => $plain($entry->getAttribute($column)) === $plain($params[$column] ?? null)),
        );
    }
}
