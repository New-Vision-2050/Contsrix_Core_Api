<?php

declare(strict_types=1);

namespace Modules\CompanyUser\Presenters;

use BasePackage\Shared\Presenters\AbstractPresenter;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Models\CompanyUser;
use Modules\CompanyUser\Models\CompanyUserCompany;
use Modules\User\Models\User;
use Illuminate\Support\Arr;

class CompanyUsersPresenter extends AbstractPresenter
{
    private CompanyUser $companyUser;

    private Company $company;

    public function __construct(Company $company,CompanyUser $companyUser)
    {
        $this->company = $company;
        $this->companyUser = $companyUser;
    }

    protected function present(bool $isListing = false): array
    {
        return [
            'id' => $this->company->id,
            'name' => $this->company->name ?? $this->company->getTranslation('name', 'ar'),
            'country_id' => $this->company->country_id,
            'roles' => RolesPresenter::collection($this->companyUser->rolesForCompany($this->company->id)),
            "phone"=>$this->companyUser->users->where('company_id', $this->company->id)->first()?->phone,
            "logo"=> $this->company->getFirstMedia("logo")?->getFullUrl(),
            // Only the user rows themselves: relations eager-loaded for other parts of
            // a response (professional data, attendance overrides...) added ~5KB per
            // user here, printed twice per employee row on records/list.
            'users' => $this->companyUser->users
                ->where('company_id', $this->company->id)
                ->map(fn (User $user) => (clone $user)->setRelations(Arr::only($user->getRelations(), ['translations'])))
                ->values(),
            'serial_no' => $this->company->serial_no ,
        ];
    }

}
