<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Modules\RoleAndPermission\Services\PermissionAudit;
use Modules\RoleAndPermission\Services\PermissionConfigService;
use Tests\TestCase;

/**
 * The permission names in modules/<Module>/Config/permissions.php: one key, one name, one format.
 */
class PermissionConfigTest extends TestCase
{
    /** @var array<string, string> */
    private array $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->permissions = (array) config('permissions.permissions');
    }

    public function test_the_modules_define_the_permissions(): void
    {
        $this->assertGreaterThan(400, count($this->permissions));
    }

    public function test_two_keys_never_share_a_name(): void
    {
        $repeated = array_keys(array_filter(array_count_values($this->permissions), fn (int $times) => $times > 1));

        $this->assertSame([], $repeated, 'Each name can belong to one key only.');
    }

    public function test_no_two_modules_define_the_same_key(): void
    {
        $owners = [];
        foreach (PermissionConfigService::getModulesWithPermissions() as $module) {
            foreach (array_keys(PermissionConfigService::getModulePermissions($module)) as $key) {
                $owners[$key][] = $module;
            }
        }

        $shared = array_filter($owners, fn (array $modules) => count($modules) > 1);

        // The modules are merged with array_merge, so the last one silently wins.
        $this->assertSame([], array_map(fn (array $modules) => implode(', ', $modules), $shared));
    }

    public function test_every_name_is_main_program_dot_sub_program_dot_action(): void
    {
        $bad = array_keys(array_filter($this->permissions, fn (string $name) => ! preg_match(PermissionAudit::NAME_FORMAT, $name)));

        $this->assertSame([], $bad, 'Use main-program.sub-program.action, or main-program.sub-program*feature.action.');
    }

    public function test_every_key_is_upper_snake_case(): void
    {
        $bad = array_filter(array_keys($this->permissions), fn (string $key) => ! preg_match('/^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)*$/', $key));

        $this->assertSame([], array_values($bad));
    }
}
