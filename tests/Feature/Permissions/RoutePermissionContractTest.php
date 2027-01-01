<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Illuminate\Support\Facades\Artisan;
use Tests\Support\ReadsRoutePermissions;
use Tests\TestCase;

/**
 * What every API route asks for, read from the registered routes (no database).
 */
class RoutePermissionContractTest extends TestCase
{
    use ReadsRoutePermissions;

    /** Routes that change data and still accept a view/list permission. Fewer is better; a new one must not appear. */
    private const WRITES_ACCEPTING_VIEW_AT_MOST = 3;

    public function test_every_permission_a_route_asks_for_is_in_the_config(): void
    {
        $this->assertSame(
            [],
            $this->audit()->run()['problems']['unknown_permission'],
            'A route asks for a permission no module defines. Check the key in Permission::KEY().',
        );
    }

    public function test_no_route_lists_the_same_permission_twice(): void
    {
        $this->assertSame([], $this->audit()->run()['problems']['repeated_permission']);
    }

    public function test_routes_that_change_data_do_not_accept_a_view_permission(): void
    {
        $writes = $this->audit()->run()['problems']['write_accepts_view'];

        $this->assertLessThanOrEqual(
            self::WRITES_ACCEPTING_VIEW_AT_MOST,
            count($writes),
            "A route that creates, updates or deletes accepts a view/list permission:\n".implode("\n", $writes),
        );
    }

    public function test_the_audit_command_runs(): void
    {
        $this->artisan('permissions:audit', ['--strict' => true])->assertExitCode(0);
    }

    public function test_the_key_list_for_the_frontend_is_plain_json(): void
    {
        $this->withoutMockingConsoleOutput()->artisan('permissions:audit', ['--keys' => true]);

        $keys = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertContains('PROJECT_TYPE_CREATE', $keys);
        $this->assertCount(count(config('permissions.permissions')), $keys);
    }
}
