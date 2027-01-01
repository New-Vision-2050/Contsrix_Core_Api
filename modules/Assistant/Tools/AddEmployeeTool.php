<?php

declare(strict_types=1);

namespace Modules\Assistant\Tools;

use Illuminate\Support\Facades\Validator;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;
use Locale;
use Modules\Assistant\Contracts\WriteTool;
use Modules\Assistant\DTO\Proposal;
use Modules\Assistant\DTO\Viewer;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Services\EmployeeScope;
use Modules\Assistant\Support\Picker;
use Modules\Assistant\Support\Words;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\CompanyUser\Requests\Employee\CreateEmployeeRequest;
use Modules\CompanyUser\Services\Employee\EmployeeCRUDService;
use Modules\Country\Models\Country;
use Modules\JobTitle\Models\JobTitle;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use Throwable;

class AddEmployeeTool implements WriteTool
{
    /** Countries tried for a phone number that was written without its country code. */
    private const PHONE_REGIONS = ['SA', 'EG'];

    public function __construct(
        private readonly EmployeeScope $employees,
        private readonly EmployeeCRUDService $service,
    ) {}

    public function name(): string
    {
        return 'add_employee';
    }

    public function description(): string
    {
        return 'يجهز إضافة موظف جديد للشركة. استدعها حتى لو المعروف الاسم فقط، وهي تسأل عن الناقص.';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'first_name' => ['type' => 'string', 'description' => 'الاسم الأول بالعربي'],
                'last_name' => ['type' => 'string', 'description' => 'باقي الاسم بالعربي'],
                'email' => ['type' => 'string'],
                'phone' => ['type' => 'string', 'description' => 'كما كتبه المستخدم'],
                'nationality' => ['type' => 'string', 'description' => 'رمز بلد الجنسية من حرفين، مثل EG أو SA. فقط لو ذكرها المستخدم'],
                'job_title' => ['type' => 'string', 'description' => 'المسمى الوظيفي'],
                'branch' => ['type' => 'string', 'description' => 'اسم الفرع من غير كلمة فرع'],
            ],
            'required' => [],
        ];
    }

    public function rules(): array
    {
        return array_fill_keys(
            ['first_name', 'last_name', 'email', 'phone', 'nationality', 'job_title', 'branch'],
            ['nullable', 'string', 'max:100'],
        );
    }

    public function permissions(): ?array
    {
        return $this->employees->permissions('CREATE', Permission::USER_CREATE());
    }

    public function prepare(array $arguments, Viewer $viewer, string $said): Proposal
    {
        $needs = [];
        $firstName = $this->arabicName($arguments['first_name'] ?? null, 'first_name', $needs);
        $lastName = $this->arabicName($arguments['last_name'] ?? null, 'last_name', $needs);
        $email = $this->email($arguments['email'] ?? null, $said, $needs);
        $phone = $this->phone($arguments['phone'] ?? null, $said, $needs);

        $country = Country::query()->where('iso2', mb_strtoupper(trim($arguments['nationality'] ?? '')))->first();
        if ($country === null) {
            $needs[] = __('assistant.field.nationality');
        }

        $jobTitles = JobTitle::query()->get()->mapWithKeys(fn (JobTitle $title) => [$title->id => $title->name]);
        $jobTitleId = Picker::pick($jobTitles, $arguments['job_title'] ?? null, __('assistant.field.job_title'), $needs);
        $branches = $this->employees->branches($viewer);
        $branchId = Picker::pick($branches, $arguments['branch'] ?? null, __('assistant.field.branch'), $needs);

        if ($needs !== []) {
            throw NotReady::needs($needs);
        }

        if (CompanyUser::query()->withoutGlobalScopes()->where('email', $email)->exists()) {
            throw new NotReady(__('assistant.employee.email_used', ['email' => $email]));
        }

        $this->employees->assertTakesEmployees($branchId, $branches[$branchId], $viewer);
        // The first user of a company becomes its owner, with every permission. Not from a chat.
        if (! User::query()->where('company_id', $viewer->user->company_id)->where('is_owner', 1)->exists()) {
            throw new NotReady(__('assistant.employee.no_owner'));
        }

        return new Proposal([
            ['label' => __('assistant.field.name'), 'value' => "{$firstName} {$lastName}"],
            ['label' => __('assistant.field.email'), 'value' => $email],
            ['label' => __('assistant.field.phone'), 'value' => $phone],
            ['label' => __('assistant.field.nationality'), 'value' => Locale::getDisplayRegion("-{$country->iso2}", app()->getLocale())],
            ['label' => __('assistant.field.job_title'), 'value' => $jobTitles[$jobTitleId]],
            ['label' => __('assistant.field.branch'), 'value' => $branches[$branchId]],
        ], [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone,
            'country_id' => (string) $country->id,
            'job_title_id' => (string) $jobTitleId,
            'branch_id' => $branchId,
            'status' => 1,
        ], __('assistant.employee.invitation', ['email' => $email]));
    }

    public function execute(array $payload, Viewer $viewer): string
    {
        $request = CreateEmployeeRequest::create('/', 'POST', $payload);
        Validator::make($payload, $request->rules(), $request->messages())->validate();

        try {
            $this->service->create($request->createCreateEmployeeDTO(), $request->createCreateCompanyUserCompanyRoleDTO());
        } catch (Throwable $e) {
            // The employee is saved before the invitation goes out, so a mail problem is not a failure.
            $isSaved = $this->employees->query($viewer)->where('users.email', $payload['email'])->exists();
            throw_unless($isSaved, $e);
            report($e);

            return __('assistant.employee.added_without_mail');
        }

        return __('assistant.employee.added');
    }

    /** @param  list<string>  $needs */
    private function arabicName(?string $name, string $field, array &$needs): ?string
    {
        $name = trim((string) $name);
        if (mb_strlen($name) < 2 || ! preg_match('/^[\p{Arabic}\s]+$/u', $name)) {
            $needs[] = __("assistant.field.{$field}");
        }

        return $name;
    }

    /** @param  list<string>  $needs */
    private function email(?string $email, string $said, array &$needs): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_contains(mb_strtolower($said), $email)) {
            $needs[] = __('assistant.field.email');
        }

        return $email;
    }

    /**
     * The users table wants "+966 501234567".
     *
     * @param  list<string>  $needs
     */
    private function phone(?string $phone, string $said, array &$needs): ?string
    {
        $phone = preg_replace('/[^\d+]/', '', Words::plain($phone));
        $digitsSaid = preg_replace('/\D/', '', Words::plain($said));
        $regions = array_unique(array_filter([tenant()?->country?->iso2, ...self::PHONE_REGIONS]));

        foreach ($phone === '' ? [] : $regions as $region) {
            try {
                $number = PhoneNumberUtil::getInstance()->parse(preg_replace('/^00/', '+', $phone), $region);
            } catch (NumberParseException) {
                continue;
            }
            $national = (string) $number->getNationalNumber();
            if (PhoneNumberUtil::getInstance()->isValidNumber($number) && str_contains($digitsSaid, $national)) {
                return "+{$number->getCountryCode()} {$national}";
            }
        }
        $needs[] = __('assistant.field.phone');

        return null;
    }
}
