<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Company\CompanyCore\Models\Company;
use Modules\User\Models\User;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * A form that only needs names gets names, and the screen of the records gets the whole record (BriefUnless).
 */
class BriefAnswerTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        // The list is of the companies beside the central one
        $this->createCompany();
        $this->company = $this->createCentralCompany();
        $this->user = $this->createEmployee($this->company);
    }

    public function test_the_user_form_picks_a_company_by_name(): void
    {
        $this->grant($this->user, config('permissions.permissions.USER_CREATE'));

        foreach ($this->companies() as $company) {
            $this->assertSame(['id', 'name'], array_keys($company));
        }
    }

    public function test_the_companies_screen_gets_everything(): void
    {
        $this->grant($this->user, config('permissions.permissions.USER_CREATE'));
        $this->grant($this->user, config('permissions.permissions.COMPANY_LIST'));

        foreach ($this->companies() as $company) {
            $this->assertArrayHasKey('email', $company);
        }
    }

    /** @return non-empty-list<array<string, mixed>> */
    private function companies(): array
    {
        $companies = $this->getJson('/api/v1/companies', [
            'Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()),
            'X-Tenant' => (string) $this->company->id,
        ])->assertSuccessful()->json('payload');
        $this->assertNotEmpty($companies);

        return $companies;
    }
}
