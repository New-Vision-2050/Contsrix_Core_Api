<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\RoleAndPermission\Services\PermissionGaps;

class PermissionsGapsCommand extends Command
{
    protected $signature = 'permissions:gaps {--active= : Count only the people who used the system in the last days}';

    protected $description = 'Count the people who can open a feature but miss one of its actions. Reads only, prints counts only';

    public function handle(PermissionGaps $gaps): int
    {
        $days = ((int) $this->option('active')) ?: null;
        $rows = [];
        foreach ($gaps->run($days) as $feature => $gap) {
            $missing = implode(', ', array_map(fn (string $action, int $people) => "{$action} {$people}", array_keys($gap['missing']), $gap['missing']));
            $rows[] = [$feature, $gap['people'], $missing];
        }
        $this->table(['feature', 'people who open it', 'people who miss'], $rows);

        $pairs = [];
        foreach ($gaps->pairs($this->neighbours(), $days) as $label => $count) {
            $pairs[] = [$label, "of {$count['people']}", "miss {$count['missing']}"];
        }
        $this->table(['screen > part of it', 'people who open the screen', 'people who miss the part'], $pairs);
        $this->line('People with any permission: '.$gaps->everyone($days));

        return self::SUCCESS;
    }

    /** @return array<string, array{list<string>, list<string>}> parts of a screen that have a permission of their own */
    private function neighbours(): array
    {
        $keys = array_keys((array) config('permissions.permissions', []));
        $starting = fn (string ...$starts) => array_values(array_filter($keys, fn (string $key) => Str::startsWith($key, $starts)));
        $settings = ['IDENTIFIER_LIST', 'LOGIN_WAY_LIST', 'DRIVER_VIEW'];
        $hrSettings = $starting('EMPLOYEE_ATTENDANCE_CONSTRAINTS_');
        $reports = ['HUMAN_RESOURCES_CHARTS_VIEW', 'HUMAN_RESOURCES_PROCEDURES_VIEW', 'HUMAN_RESOURCES_SERVICES_VIEW'];
        $website = $starting('WEBSITE_', 'FOUNDER_', 'CATEGORY_WEBSITE_', 'SOCIAL_MEDIA_LINK_');
        $projects = ['PROJECT_MANAGEMENT_LIST'];

        return [
            'store home > orders chart' => [['ECOMMERCE_DASHBOARD_VIEW'], ['ECOMMERCE_DASHBOARD_ORDERS_CHART']],
            'store home > warehouses table' => [['ECOMMERCE_DASHBOARD_VIEW'], ['ECOMMERCE_DASHBOARD_WAREHOUSES_TABLE']],
            'store home > orders' => [['ECOMMERCE_DASHBOARD_VIEW'], ['ECOMMERCE_ORDER_LIST']],
            'store pages > features' => [$starting('ECOMMERCE_BANNER_'), ['ECOMMERCE_FEATURE_LIST']],
            'store pages > branches' => [$starting('ECOMMERCE_BANNER_'), ['ECOMMERCE_STORE_BRANCH_LIST']],
            'hr settings > advances' => [$hrSettings, ['ADVANCE_POLICY_LIST']],
            'hr settings > leave types' => [$hrSettings, ['LEAVE_TYPE_LIST']],
            'hr settings > leave policies' => [$hrSettings, ['LEAVE_POLICY_LIST']],
            'hr settings > holidays' => [$hrSettings, ['PUBLIC_HOLIDAY_LIST']],
            'hr work panel > reports' => [$reports, ['REPORT_LIST']],
            'hr work panel > task report' => [$reports, ['EMPLOYEE_TASK_REPORT_VIEW']],
            'forums > reports' => [['FORUM_LIST'], ['FORUM_REPORT_LIST']],
            'system settings > countries' => [$settings, ['COUNTRY_LIST']],
            'system settings > identifiers' => [$settings, ['IDENTIFIER_LIST']],
            'system settings > login ways' => [$settings, ['LOGIN_WAY_LIST']],
            'system settings > providers' => [$settings, ['DRIVER_VIEW']],
            'price offers > add a request' => [['PRICE_OFFER_LIST'], ['CLIENT_REQUEST_CREATE']],
            'client settings > terms' => [['CLIENT_SETTING_UPDATE'], ['TERM_SETTING_VIEW']],
            'client settings > services' => [['CLIENT_SETTING_UPDATE'], ['TERM_SERVICE_SETTING_VIEW']],
            'projects > requirements' => [$projects, ['PROJECT_REQUIREMENT_LIST']],
            'projects > managements and districts' => [$projects, ['PROJECT_TYPE_UPDATE']],
            'packages > programs' => [['PACKAGE_LIST'], ['COMPANY_ACCESS_PROGRAM_VIEW']],
            'profile > advance policy' => [['PROFILE_CONTRACT_WORK_VIEW'], ['ADVANCE_POLICY_ASSIGN']],
            'profile > extra attendance rules' => [['PROFILE_EMPLOYMENT_INFO_UPDATE'], ['EMPLOYEE_ATTENDANCE_CONSTRAINTS_UPDATE']],
            'website > services page' => [$website, ['WEBSITE_OUR_SERVICE_VIEW', 'WEBSITE_OUR_SERVICE_UPDATE']],
            'website > about page' => [$website, ['WEBSITE_ABOUT_US_VIEW', 'WEBSITE_ABOUT_US_UPDATE']],
            'website > home page' => [$website, ['WEBSITE_HOME_PAGE_SETTING_VIEW', 'WEBSITE_HOME_PAGE_SETTING_UPDATE']],
            'website > founders' => [$website, $starting('FOUNDER_')],
            'website > news' => [$website, $starting('WEBSITE_NEWS_')],
        ];
    }
}
