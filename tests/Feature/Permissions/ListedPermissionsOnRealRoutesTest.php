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
        $this->holding('SUB_ENTITY_LIST');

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
