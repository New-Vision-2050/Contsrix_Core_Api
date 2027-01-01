<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use Modules\RoleAndPermission\Access\ApiAccess;
use Modules\RoleAndPermission\Access\ApiAccessRules;
use Tests\TestCase;

/**
 * The routes that open to whoever is signed in, or to everyone, in one list: open-routes.php. A route that is opened by
 * mistake passes every other test, because they read the same rules.
 */
class OpenRoutesTest extends TestCase
{
    public function test_no_other_route_is_open(): void
    {
        $open = [];
        foreach (app(ApiAccessRules::class)->all() as $label => $rule) {
            $word = array_values(array_intersect(ApiAccess::OPEN, $rule))[0] ?? null;
            if ($word !== null) {
                $open[$word][] = $label;
            }
        }
        $listed = array_map(fn (array $groups) => array_merge(...array_values($groups)), require __DIR__.'/open-routes.php');

        foreach (ApiAccess::OPEN as $word) {
            $this->assertSame([], array_values(array_diff($open[$word] ?? [], $listed[$word] ?? [])),
                "These became '{$word}'. If that is meant, add them to open-routes.php under the reason; '{$word}' needs a test with another person's record.");
            $this->assertSame([], array_values(array_diff($listed[$word] ?? [], $open[$word] ?? [])), 'These are not open any more: take them out of open-routes.php.');
        }
    }

    /** Only the rules can open an API, so nothing may sit beside them. */
    public function test_the_routes_outside_the_api_are_known(): void
    {
        $known = '#^(_|up$|/$|health$|storage/|telescope|tenancy/assets|broadcasting/auth$|sanctum/|perf/report$|twilio/voice$|horizon|pulse|livewire|octane)#';
        $other = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') && ! preg_match($known, $route->uri())) {
                $other[] = $route->methods()[0].' '.$route->uri();
            }
        }

        $this->assertSame([], $other, 'An address outside api/ has no access rule. Move it into a module, or say here why it is safe.');
    }
}
