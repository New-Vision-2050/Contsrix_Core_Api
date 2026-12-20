<?php

declare(strict_types=1);

namespace Tests\Unit\Attendance;

use Modules\Attendance\Models\Attendance;
use Modules\Attendance\Services\LocationTrackingService;
use PHPUnit\Framework\TestCase;

class LocationTrackingSortTest extends TestCase
{
    public function test_keeps_points_that_are_already_in_order(): void
    {
        $points = [
            ['timestamp' => '2026-12-20T08:00:00Z', 'n' => 1],
            ['timestamp' => '2026-12-20T08:00:00Z', 'n' => 2],
            ['timestamp' => '2026-12-20T08:01:00Z', 'n' => 3],
        ];

        $this->assertSame($points, LocationTrackingService::sortByTimestamp($points));
    }

    public function test_sorts_late_points_into_place_and_keeps_ties_in_arrival_order(): void
    {
        $points = [
            ['timestamp' => '2026-12-20T08:02:00Z', 'n' => 1],
            ['timestamp' => '2026-12-20T08:00:00Z', 'n' => 2],
            ['timestamp' => '2026-12-20T10:00:00+02:00', 'n' => 3], // 08:00Z
            ['timestamp' => '2026-12-20T08:01:00Z', 'n' => 4],
        ];

        $sorted = LocationTrackingService::sortByTimestamp($points);

        $this->assertSame([2, 3, 4, 1], array_column($sorted, 'n'));
    }

    public function test_location_trail_is_not_audited(): void
    {
        $this->assertContains('location_tracking', (new Attendance())->getAuditExclude());
    }
}
