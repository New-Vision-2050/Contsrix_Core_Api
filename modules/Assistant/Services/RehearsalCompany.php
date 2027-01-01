<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Support\Facades\DB;
use Modules\Company\CompanyCore\DTO\CreateCompanyDTO;
use Modules\Company\CompanyCore\Models\Company;
use Modules\Company\CompanyCore\Services\CompanyCRUDService;
use Modules\Company\ManagementHierarchy\Models\ManagementHierarchy;
use Modules\CompanyUser\DTO\CreateCompanyUserCompanyRoleDTO;
use Modules\CompanyUser\DTO\Employee\CreateEmployeeDTO;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\CompanyUser\Repositories\CompanyUserRepository;
use Modules\JobTitle\Models\JobTitle;
use Modules\ProcedureSetting\Models\ProcedureSettingStep;
use Modules\User\Models\User;
use Ramsey\Uuid\Uuid;

/** A company with made-up data only, to try the assistant in. Never on production. */
class RehearsalCompany
{
    private const NAME = 'botlab';

    private const EMAIL = 'owner@botlab.test';

    /** Of a long random password that is kept outside the code. */
    private const PASSWORD = '$2y$12$.KggzWm3uVSkLgZBS./QOuFJqZ4E2WBQZi.0qobDnE/C4EdsOH.Qi';

    public function __construct(
        private readonly CompanyCRUDService $companies,
        private readonly CompanyUserRepository $people,
    ) {}

    /** @param  string  $domain  the dashboard's own, which the new company gets a name under */
    public function owner(string $domain): User
    {
        $company = Company::query()->where('user_name', self::NAME)->first() ?? $this->create($domain);
        tenancy()->initialize($company);
        // Its people are made up, and so are their phones.
        ProcedureSettingStep::query()->whereHas('procedureSetting', fn ($setting) => $setting->where('company_id', $company->id))
            ->update(array_fill_keys(['notify_by_email', 'notify_by_sms', 'notify_by_whatsapp', 'notify_by_voice'], false));

        return User::query()->where('company_id', $company->id)->where('is_owner', 1)->first() ?? $this->createOwner($company);
    }

    private function create(string $domain): Company
    {
        // As if the first user of all added it from the companies screen.
        $admin = User::query()->withoutTenancy()->oldest()->firstOrFail();
        auth()->setUser($admin);
        request()->headers->set('X-DOMAIN', $domain);

        return $this->companies->create(new CreateCompanyDTO(
            name: 'شركة تجربة المساعد',
            userName: self::NAME,
            countryId: (string) DB::table('countries')->where('iso2', 'SA')->value('id'),
            companyFieldId: DB::table('company_fields')->limit(1)->pluck('id')->all(),
            generalManagerId: (string) $admin->id,
        ));
    }

    private function createOwner(Company $company): User
    {
        $branch = ManagementHierarchy::query()->where(['company_id' => $company->id, 'type' => 'branch'])->oldest('id')->firstOrFail();
        $this->people->createCompanyUser(
            (new CreateEmployeeDTO('مالك', 'التجربة', self::EMAIL, (string) $company->country_id, '+966550000001', (string) JobTitle::query()->value('id'), 1, (int) $branch->id))->toArray(),
            (new CreateCompanyUserCompanyRoleDTO(Uuid::fromString($company->id), (string) CompanyUserRole::EMPLOYEE->value, status: 1))->toArray(),
            [$branch->id],
        );
        // Not through the model: it takes hashes of its own cost only.
        DB::table('users')->where(['company_id' => $company->id, 'email' => self::EMAIL])->update(['password' => self::PASSWORD]);

        return User::query()->where(['company_id' => $company->id, 'email' => self::EMAIL])->firstOrFail();
    }
}
