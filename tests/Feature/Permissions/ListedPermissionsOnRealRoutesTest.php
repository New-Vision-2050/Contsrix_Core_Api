<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Modules\Company\CompanyCore\Models\Company;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\User\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

/**
 * Real routes that list more than one permission: the screen that calls them may hold any one of those.
 */
class ListedPermissionsOnRealRoutesTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    private const REFUSAL = 'User does not have the right permissions.';

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->createCompany();
        $this->user = $this->createEmployee($this->company);
    }

    /**
     * method, uri, permission key the screen holds.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function screensThatMustGetThrough(): array
    {
        return [
            'company profile: address tab' => ['GET', 'companies/company-profile/company-address', 'COMPANY_PROFILE_ADDRESS_VIEW'],
            'company profile: branches tab' => ['GET', 'companies/company-profile/company-branches', 'COMPANY_PROFILE_BRANCH_LIST'],
            'company profile: legal data tab' => ['GET', 'companies/company-profile/company-legal-data', 'COMPANY_PROFILE_LEGAL_DATA_VIEW'],
            'company profile: documents tab' => ['GET', 'companies/company-profile/company-official-documents', 'COMPANY_PROFILE_OFFICIAL_DOCUMENT_VIEW'],
            'company profile: one branch' => ['GET', 'companies/company-profile/company-legal-data', 'COMPANY_PROFILE_BRANCH_VIEW'],
            'company profile: pick an address on the map' => ['POST', 'companies/company-profile/national-address', 'COMPANY_PROFILE_ADDRESS_VIEW'],
            'organization: list' => ['GET', 'management_hierarchies', 'ORGANIZATION_MANAGEMENT_VIEW'],
            'organization: tree' => ['GET', 'management_hierarchies/tree', 'ORGANIZATION_MANAGEMENT_VIEW'],
            'organization: direct children' => ['GET', 'management_hierarchies/tree-direct-children', 'ORGANIZATION_MANAGEMENT_VIEW'],
            'organization: one management' => ['GET', 'management_hierarchies/1', 'ORGANIZATION_MANAGEMENT_VIEW'],
            'store: edit a banner' => ['GET', 'ecommerce/dashboard/banners/1', 'ECOMMERCE_BANNER_UPDATE'],
            'store: edit a brand' => ['GET', 'ecommerce/dashboard/brands/1', 'ECOMMERCE_ECO_BRAND_UPDATE'],
            'store: edit a category' => ['GET', 'ecommerce/dashboard/categories/1', 'ECOMMERCE_CATEGORY_UPDATE'],
            'store: edit a coupon' => ['GET', 'ecommerce/dashboard/coupons/1', 'ECOMMERCE_COUPON_UPDATE'],
            'store: edit a product' => ['GET', 'ecommerce/dashboard/products/1', 'ECOMMERCE_PRODUCT_UPDATE'],
            'store: edit a warehouse' => ['GET', 'ecommerce/warehouses/1', 'ECOMMERCE_WAREHOUSE_UPDATE'],
            'client requests: price offers screen' => ['GET', 'client-requests', 'PRICE_OFFER_LIST'],
            'store: change the status of orders' => ['PATCH', 'ecommerce/dashboard/orders/bulk-status', 'ECOMMERCE_ORDER_UPDATE'],
            'company profile: make a branch the main one' => ['POST', 'management_hierarchies/make-branch-main/1', 'COMPANY_PROFILE_BRANCH_UPDATE'],
            'reports: pick a template for a new report' => ['GET', 'reports/templates', 'REPORT_CREATE'],
            'reports: download a report from its page' => ['GET', 'reports/1/download', 'REPORT_VIEW'],
            'roles: switch a role on or off' => ['PATCH', 'role_and_permissions/roles/1/status', 'ROLE_ACTIVATE'],
            'permissions: switch a permission on or off' => ['PATCH', 'role_and_permissions/permissions/1/status', 'PERMISSION_ACTIVATE'],
            'projects: pick a type while adding a project' => ['GET', 'project-types/roots', 'PROJECT_MANAGEMENT_CREATE'],
            'projects: pick a sub type while adding a project' => ['GET', 'project-types/1/children', 'PROJECT_MANAGEMENT_CREATE'],
            'projects: tabs of an open project' => ['GET', 'project-types/1/schemas', 'PROJECT_MANAGEMENT_VIEW'],
            'projects: pick a client company while adding a project' => ['GET', 'companies/clients', 'PROJECT_MANAGEMENT_CREATE'],
            'companies: pick the support manager of a new company' => ['GET', 'users/admin-users', 'COMPANY_CREATE'],
            'client requests: pick the support manager of a new client' => ['GET', 'users/admin-users', 'CLIENT_REQUEST_CREATE'],
            'users: list of support managers' => ['GET', 'users/admin-users', 'USER_LIST'],
            'client requests: pick a project type' => ['GET', 'project-types/roots', 'CLIENT_REQUEST_CREATE'],
            'client requests: pick a client company' => ['GET', 'companies/clients', 'CLIENT_REQUEST_CREATE'],
            'client requests: pick a broker company' => ['GET', 'companies/brokers', 'CLIENT_REQUEST_CREATE'],
            'client requests: pick a service' => ['GET', 'term-service-settings', 'CLIENT_REQUEST_CREATE'],
            'client settings: project types of the services' => ['GET', 'project-types/roots', 'TERM_SERVICE_SETTING_LIST'],
            'price offers: numbers on top' => ['GET', 'client-requests/price-offer/widgets', 'PRICE_OFFER_LIST'],
            'organization: branches on the structure screen' => ['GET', 'companies/company-profile/company-branches', 'ORGANIZATION_BRANCH_VIEW'],
            'work panel: branches beside the procedures' => ['GET', 'companies/company-profile/company-branches', 'HUMAN_RESOURCES_PROCEDURES_VIEW'],
            'store: pick a brand for a product' => ['GET', 'ecommerce/dashboard/brands', 'ECOMMERCE_PRODUCT_CREATE'],
            'store: pick a category for a product' => ['GET', 'ecommerce/dashboard/categories', 'ECOMMERCE_PRODUCT_CREATE'],
            'store: pick a warehouse for a product' => ['GET', 'ecommerce/warehouses', 'ECOMMERCE_PRODUCT_CREATE'],
            'store: pick a product for an order' => ['GET', 'ecommerce/dashboard/products', 'ECOMMERCE_ORDER_CREATE'],
            'store: pick a payment method for an order' => ['GET', 'ecommerce/dashboard/payment_methods', 'ECOMMERCE_ORDER_CREATE'],
            'store: pick a product for a deal' => ['GET', 'ecommerce/dashboard/products', 'ECOMMERCE_FEATURE_DEAL_CREATE'],
            'profile: pick a job type' => ['GET', 'job_types/list', 'PROFILE_EMPLOYMENT_INFO_UPDATE'],
            'profile: pick an attendance rule' => ['GET', 'attendance/constraints/list', 'PROFILE_EMPLOYMENT_INFO_UPDATE'],
            'profile: attendance rules of the employee' => ['GET', 'attendance/constraints/users/1/additional', 'PROFILE_EMPLOYMENT_INFO_VIEW'],
            'reports: pick an attendance rule for a new report' => ['GET', 'attendance/constraints', 'REPORT_CREATE'],
            'task distribution: pick a project type' => ['GET', 'project-types/roots', 'TASK_DISTRIBUTION_SETTING_VIEW'],
            'organization: pick job types for a management' => ['GET', 'job_types/list', 'ORGANIZATION_MANAGEMENT_CREATE'],
            'organization: pick job types for a department' => ['GET', 'job_types/list', 'ORGANIZATION_DEPARTMENT_CREATE'],
            'users settings: pick the main table of a new form' => ['GET', 'sub_entities/super_entities/list', 'SUB_ENTITY_CREATE'],
            'client settings: pick the terms of a service' => ['GET', 'term-settings/tree', 'TERM_SERVICE_SETTING_CREATE'],
            'projects: status types of the notifications' => ['GET', 'projects/notifications/site-status-types/with-keys', 'PROJECT_MANAGEMENT_VIEW'],
            'notifications: site status types' => ['GET', 'projects/notifications/site-status-types', 'PROJECT_NOTIFICATION_SITE_STATUS_TYPE_LIST'],
            'notifications: add a site status type' => ['POST', 'projects/notifications/site-status-types', 'PROJECT_NOTIFICATION_SITE_STATUS_TYPE_CREATE'],
        ];
    }

    /**
     * Routes that change data or show personal documents ask for their own permission only.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function screensThatMustStayOut(): array
    {
        return [
            'company profile: update legal data with a branch view' => ['POST', 'companies/company-profile/legal-data/update', 'COMPANY_PROFILE_BRANCH_VIEW'],
            'company profile: delete legal data with a branch view' => ['DELETE', 'companies/company-profile/legal-data/1', 'COMPANY_PROFILE_BRANCH_VIEW'],
            'company profile: update the address with a branch view' => ['PUT', 'companies/company-profile/national-address/1', 'COMPANY_PROFILE_BRANCH_VIEW'],
            'profile: change attendance rules with the job data permission' => ['POST', 'attendance/constraints/users/1/additional', 'PROFILE_EMPLOYMENT_INFO_UPDATE'],
            'projects: add a project type with a project permission' => ['POST', 'project-types', 'PROJECT_MANAGEMENT_CREATE'],
            'projects: list all companies with a project permission' => ['GET', 'companies', 'PROJECT_MANAGEMENT_CREATE'],
            'store: add a brand with a product permission' => ['POST', 'ecommerce/dashboard/brands', 'ECOMMERCE_PRODUCT_CREATE'],
            'organization: update with a management view' => ['PUT', 'management_hierarchies/1', 'ORGANIZATION_MANAGEMENT_VIEW'],
            'organization: delete with a management delete' => ['DELETE', 'management_hierarchies/1', 'ORGANIZATION_MANAGEMENT_DELETE'],
            'profile: contact data with an address section permission' => ['GET', 'company-users/show-contact-information', 'PROFILE_ADDRESS_INFO_VIEW'],
            'profile: identity documents with a residence section permission' => ['GET', 'company-users/show-identity-data', 'PROFILE_RESIDENCE_INFO_VIEW'],
            'profile: update contact data with an address section permission' => ['PUT', 'company-users/contact-info', 'PROFILE_ADDRESS_INFO_UPDATE'],
            'notifications: add a site status type with its list permission' => ['POST', 'projects/notifications/site-status-types', 'PROJECT_NOTIFICATION_SITE_STATUS_TYPE_LIST'],
            'roles: edit a role with the permission to switch it' => ['PUT', 'role_and_permissions/roles/1', 'ROLE_ACTIVATE'],
            'profile: update identity data with a passport section permission' => ['POST', 'company-users/identity-data', 'PROFILE_PASSPORT_INFO_UPDATE'],
        ];
    }

    #[DataProvider('screensThatMustGetThrough')]
    public function test_the_permission_of_the_screen_opens_the_route(string $method, string $uri, string $key): void
    {
        $this->holding($key);

        $this->assertNotRefused($this->send($method, $uri));
    }

    #[DataProvider('screensThatMustGetThrough')]
    public function test_a_user_with_only_an_unrelated_permission_is_still_refused(string $method, string $uri): void
    {
        $this->holding('WEBSITE_ICON_LIST');

        $this->assertRefused($this->send($method, $uri));
    }

    #[DataProvider('screensThatMustStayOut')]
    public function test_writes_and_personal_documents_do_not_open_for_another_permission(string $method, string $uri, string $key): void
    {
        $this->holding($key);

        $this->assertRefused($this->send($method, $uri));
    }

    private function holding(string $key): void
    {
        $this->grant($this->user, Permission::$key(), $key);
    }

    private function send(string $method, string $uri): TestResponse
    {
        return $this->actingAs($this->user->fresh(), 'api')
            ->withHeaders(['X-Tenant' => (string) $this->company->id, 'Accept' => 'application/json'])
            ->json($method, "/api/v1/{$uri}");
    }

    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame(self::REFUSAL, $response->json('error'), 'Expected the permission refusal, got '.$response->getStatusCode());
    }

    private function assertNotRefused(TestResponse $response): void
    {
        $this->assertNotSame(self::REFUSAL, $response->json('error'), 'The permission of the screen was refused.');
    }
}
