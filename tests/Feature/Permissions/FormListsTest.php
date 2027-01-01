<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Support\Facades\DB;
use Modules\Company\CompanyCore\Models\Company;
use Modules\CompanyUser\Enum\CompanyUserRole;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\Support\CreatesRecords;
use Tests\Support\RecordsReachedRoutes;
use Tests\TestCase;

/**
 * Who may save a form can fill it: written from what the forms of the site call, and not from the access rules. A form that
 * calls a new address gets it here too.
 */
class FormListsTest extends TestCase
{
    use CreatesCompanies;
    use CreatesRecords;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
        $this->app->instance(ControllerDispatcher::class, new RecordsReachedRoutes);
    }

    /**
     * The permissions that open the form, each by itself, and the addresses that it loads. "client.CREATE" is a permission of
     * the clients table, and {person} somebody in the table that the form is about.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function forms(): array
    {
        $structure = 'management_hierarchies/list';
        $places = ['countries', 'countries/get-country-states-cities'];
        $person = [...$places, $structure, 'company-users/brokers', 'job_titles/list'];
        $project = ['company-users/employees', $structure, 'project-types/roots', 'companies/clients', 'company-users/clients'];
        $copy = ['management_hierarchies/non-copied', 'company-users/employees', $structure, 'users'];

        return [
            'add a user' => [['USER_CREATE'], ['companies', ...$person]],
            'add an employee' => [['employee.CREATE', 'USER_CREATE'], $person],
            'edit an employee' => [['employee.UPDATE', 'USER_UPDATE'], ['users/{person}?role=1', ...$person]],
            'add a client' => [['client.CREATE', 'USER_CREATE', 'CLIENT_REQUEST_CREATE', 'CLIENT_REQUEST_UPDATE'], ['company_fields', ...$person]],
            'edit a client' => [['client.UPDATE', 'USER_UPDATE'], ['users/{person}?role=2', ...$person]],
            'add a broker' => [['broker.CREATE', 'USER_CREATE', 'CLIENT_REQUEST_CREATE', 'CLIENT_REQUEST_UPDATE'], ['company_fields', ...$places, $structure, 'job_titles/list']],
            'edit a broker' => [['broker.UPDATE', 'USER_UPDATE'], ['users/{person}?role=3', ...$places, $structure, 'job_titles/list']],
            'add a client request' => [['CLIENT_REQUEST_CREATE'], [
                'companies/brokers', 'companies/clients', 'company-users/employees', 'company-users/brokers', 'company-users/clients',
                'term-service-settings/all', $structure, 'client-requests/client-request-services', 'client-requests/client-request-types',
                'users/admin-users',
            ]],
            'the terms of a service' => [['TERM_SERVICE_SETTING_CREATE'], ['term-settings/tree']],
            'add a project' => [['PROJECT_MANAGEMENT_CREATE'], $project],
            'edit a project' => [['PROJECT_MANAGEMENT_UPDATE'], $project],
            'add a maintenance notification' => [['PROJECT_NOTIFICATION_CREATE'], ['projects/notifications/notification-types', 'projects/notifications/contractors', 'projects/notifications/site-status-types/with-keys']],
            'add a project type' => [['PROJECT_TYPE_CREATE'], ['project-types/roots']],
            'add a branch' => [['COMPANY_PROFILE_BRANCH_CREATE'], [...$places, 'users']],
            'add a management' => [['ORGANIZATION_MANAGEMENT_CREATE'], [...$copy, 'job_types/list']],
            'add a department' => [['ORGANIZATION_DEPARTMENT_CREATE'], ['management_hierarchies/non-copied', $structure, 'job_types/list']],
            'copy a management or a department' => [['ORGANIZATION_MANAGEMENT_CREATE', 'ORGANIZATION_MANAGEMENT_UPDATE', 'ORGANIZATION_DEPARTMENT_CREATE'], $copy],
            'add a job title' => [['ORGANIZATION_JOB_TITLE_CREATE'], ['job_types/list']],
            'add an attendance rule' => [['EMPLOYEE_ATTENDANCE_CONSTRAINTS_CREATE'], [$structure, 'attendance/constraints/types']],
            'the employees of an attendance rule' => [['EMPLOYEE_ATTENDANCE_CONSTRAINTS_UPDATE'], ['company-users/employees', 'attendance/constraints/list']],
            'add a leave policy' => [['LEAVE_POLICY_CREATE'], ['leave-types', 'leave-policy-categories']],
            'a medical insurance subscription' => [['MEDICAL_INSURANCE_CREATE', 'MEDICAL_INSURANCE_UPDATE'], ['company-users/employees', 'medical-insurances']],
            'the steps of a procedure' => [['HR_PROCEDURE_SETTING_UPDATE', 'CLIENT_PROCEDURE_SETTING_UPDATE'], ['company-users/employees', 'procedure-settings/types']],
            'the job data of a person' => [['PROFILE_EMPLOYMENT_INFO_UPDATE'], [$structure, 'attendance/constraints/list', 'job_titles/list', 'job_types/list']],
            'the extra attendance rules of a person' => [['EMPLOYEE_ATTENDANCE_CONSTRAINTS_UPDATE'], [$structure, 'attendance/constraints/list', 'role_and_permissions/roles']],
            'the contract of a person' => [['PROFILE_CONTRACT_WORK_UPDATE'], ['type_working_hours', 'right_terminates', 'leave-policy-categories']],
            'the salary of a person' => [['PROFILE_SALARY_INFO_UPDATE'], ['periods', 'salary_types']],
            'a bank account' => [['PROFILE_BANK_INFO_CREATE'], ['countries', 'currencies', 'bank_type_accounts', 'banks']],
            'a relative' => [['PROFILE_MARITAL_STATUS_CREATE'], ['marital_statuses']],
            'the legal data of the company' => [['COMPANY_PROFILE_LEGAL_DATA_CREATE'], ['company_registration_types']],
            'an official document of the company' => [['COMPANY_PROFILE_OFFICIAL_DOCUMENT_CREATE'], ['document_types']],
            'add a table to the program settings' => [['SUB_ENTITY_CREATE'], ['programs', 'job_titles/list', 'programs/sub_entities/list']],
            'copy or move a file' => [['FILE_UPDATE'], ['users', 'folders/get-all-folders']],
            'add a product' => [['ECOMMERCE_PRODUCT_CREATE'], ['units', 'ecommerce/warehouses', 'ecommerce/dashboard/brands', 'ecommerce/dashboard/categories', 'countries']],
            'add an order' => [['ECOMMERCE_ORDER_CREATE'], ['company-users/clients', 'ecommerce/dashboard/products', 'ecommerce/dashboard/payment_methods']],
            'add a coupon' => [['ECOMMERCE_COUPON_CREATE'], ['company-users/clients']],
            'the deal of the day' => [['ECOMMERCE_DEAL_DAY_CREATE'], ['ecommerce/dashboard/products']],
            'add a warehouse' => [['ECOMMERCE_WAREHOUSE_CREATE'], ['countries', 'countries/cities']],
            'a category of the website' => [['CATEGORY_WEBSITE_CMS_CREATE'], ['categories-website/categeory-types']],
            'an icon of the website' => [['WEBSITE_ICON_CREATE'], ['website-icons/category-types']],
        ];
    }

    /**
     * Forms that are only in the central company.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function centralForms(): array
    {
        return [
            'add a company' => [['COMPANY_CREATE'], ['company_fields', 'currencies', 'job_titles/list', 'countries', 'users/admin-users']],
            'add a package' => [['PACKAGE_CREATE'], ['countries', 'company_fields', 'company_access_programs/list']],
            'add a program of companies' => [['COMPANY_ACCESS_PROGRAM_CREATE'], ['role_and_permissions/permissions/hierarchy/detailed', 'company_fields', 'company_types', 'countries']],
        ];
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $addresses
     */
    #[DataProvider('forms')]
    public function test_each_permission_of_a_form_fills_it(array $keys, array $addresses): void
    {
        $this->assertFills($keys, $addresses);
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $addresses
     */
    #[DataProvider('centralForms')]
    public function test_a_form_of_the_central_company_fills_there(array $keys, array $addresses): void
    {
        $this->company = $this->createCentralCompany();
        $this->assertFills($keys, $addresses);
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $addresses
     */
    private function assertFills(array $keys, array $addresses): void
    {
        $refused = [];
        foreach ($keys as $key) {
            $this->user = $this->createEmployee($this->company);
            $person = $this->createEmployee($this->company);
            $this->give($key, $person);
            $headers = ['Authorization' => 'Bearer '.auth('api')->login($this->user->fresh()), 'X-Tenant' => (string) $this->company->id];
            foreach ($addresses as $address) {
                if ($this->getJson('/api/v1/'.str_replace('{person}', (string) $person->id, $address), $headers)->json('error') === self::REFUSAL) {
                    $refused[] = "{$key}: {$address}";
                }
            }
        }

        $this->assertSame([], $refused);
    }

    private function give(string $key, User $person): void
    {
        if (! str_contains($key, '.')) {
            $name = config("permissions.permissions.{$key}");
            $this->assertNotNull($name, "There is no permission {$key}");
            $this->grant($this->user, $name, $key);

            return;
        }

        [$role, $action] = explode('.', $key);
        $role = constant(CompanyUserRole::class.'::'.strtoupper($role));
        DB::table('company_users_companies')->where('global_company_user_id', $person->global_company_user_id)->update(['role' => (string) $role->value]);
        $slug = $this->table($role);
        $this->grant($this->user, "client-relations.{$slug}.".strtolower($action), "DYNAMIC.{$slug}_{$action}");
    }
}
