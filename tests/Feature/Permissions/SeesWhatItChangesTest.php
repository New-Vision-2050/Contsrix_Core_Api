<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Modules\RoleAndPermission\Access\SeesWhatItChanges;
use Tests\TestCase;

class SeesWhatItChangesTest extends TestCase
{
    public function test_whoever_may_change_a_thing_may_see_it(): void
    {
        $this->assertContains('hr.leave*type.update', SeesWhatItChanges::names(['hr.leave*type.list']));
        $this->assertContains('hr.leave*type.view', SeesWhatItChanges::names(['hr.leave*type.list']));
        $this->assertContains('hr.leave*type.delete', SeesWhatItChanges::names(['hr.leave*type.view']));
    }

    public function test_adding_or_seeing_is_not_enough_for_anything_else(): void
    {
        $list = SeesWhatItChanges::names(['hr.leave*type.list']);
        $this->assertNotContains('hr.leave*type.create', $list);
        $this->assertNotContains('hr.leave*type.list', SeesWhatItChanges::names(['hr.leave*type.view']));
        foreach (['create', 'update', 'delete', 'export', 'approve'] as $action) {
            $this->assertSame(["hr.leave*type.{$action}"], SeesWhatItChanges::names(["hr.leave*type.{$action}"]));
        }
    }

    /** The frontend goes by the keys, and the backend by the names. */
    public function test_keys_and_names_lead_to_the_same_permissions(): void
    {
        $keys = array_flip((array) config('permissions.permissions'));
        $different = [];
        foreach ($keys as $name => $key) {
            if (! preg_match('/^(.+)_(LIST|VIEW)$/', $key, $part)) {
                continue;
            }
            $byName = array_diff(SeesWhatItChanges::names([$name]), [$name]);
            $byName = array_values(array_intersect_key($keys, array_flip($byName)));
            $byKey = array_intersect(array_map(
                fn (string $action) => $part[1].'_'.strtoupper(str_replace('-', '_', $action)),
                SeesWhatItChanges::actions($part[2]),
            ), $keys);
            sort($byName);
            sort($byKey);
            $byName === array_values($byKey) || $different[$key] = [$byName, $byKey];
        }
        unset($different['EMPLOYEE_TASK_ADMIN_LIST']);

        $this->assertSame([], $different);
    }
}
