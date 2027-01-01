<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\RoleAndPermission\Enums\Permission;
use Modules\RoleAndPermission\Services\PermissionGaps;
use Tests\Support\CreatesCompanies;
use Tests\TestCase;

class PermissionGapsTest extends TestCase
{
    use CreatesCompanies;
    use DatabaseTransactions;

    public function test_it_counts_who_opens_a_feature_and_misses_an_action(): void
    {
        DB::table('model_has_roles')->delete();
        $company = $this->createCompany();
        $reader = $this->createEmployee($company);
        $editor = $this->createEmployee($company);
        $gone = $this->createEmployee($company);
        foreach ([$reader, $editor, $gone] as $user) {
            $this->grant($user, Permission::ECOMMERCE_ORDER_LIST());
        }
        $this->grant($editor, Permission::ECOMMERCE_ORDER_UPDATE());
        DB::table('users')->where('id', $gone->id)->update(['deleted_at' => now()]);

        $gap = app(PermissionGaps::class)->run()['ecommerce.order*order'];

        $this->assertSame(2, $gap['people']);
        $this->assertSame(1, $gap['missing']['update']);
        $this->assertSame(2, $gap['missing']['delete']);
        $this->assertArrayNotHasKey('list', $gap['missing']);
        $this->artisan('permissions:gaps')->assertExitCode(0);
    }

    public function test_it_can_count_only_the_people_who_used_the_system_lately(): void
    {
        DB::table('model_has_roles')->delete();
        $company = $this->createCompany();
        foreach ([2, 60, null] as $daysAgo) {
            $user = $this->createEmployee($company);
            $this->grant($user, Permission::ECOMMERCE_ORDER_LIST());
            $daysAgo === null || DB::table('api_request_logs')->insert([
                'user_id' => (string) $user->id, 'method' => 'GET', 'path' => 'api/v1/users/me', 'created_at' => now()->subDays($daysAgo),
            ]);
        }

        $this->assertSame(1, app(PermissionGaps::class)->run(30)['ecommerce.order*order']['people']);
        $this->artisan('permissions:gaps', ['--active' => 30])->assertExitCode(0);
    }

    public function test_it_counts_who_opens_a_screen_and_misses_a_part_of_it(): void
    {
        DB::table('model_has_roles')->delete();
        $company = $this->createCompany();
        $one = $this->createEmployee($company);
        $both = $this->createEmployee($company);
        $this->grant($one, Permission::ECOMMERCE_DASHBOARD_VIEW());
        $this->grant($both, Permission::ECOMMERCE_DASHBOARD_VIEW());
        $this->grant($both, Permission::ECOMMERCE_ORDER_LIST());

        $gaps = app(PermissionGaps::class);

        $this->assertSame(
            ['store' => ['people' => 2, 'missing' => 1]],
            $gaps->pairs(['store' => [['ECOMMERCE_DASHBOARD_VIEW'], ['ECOMMERCE_ORDER_LIST']]]),
        );
        $this->assertSame(2, $gaps->everyone());
    }
}
