<?php

declare(strict_types=1);

namespace Modules\Attendance\Tests\Unit\Services;

use Carbon\Carbon;
use Modules\Attendance\Contracts\BehavioralConstraintServiceInterface;
use Modules\Attendance\Contracts\ComplianceConstraintServiceInterface;
use Modules\Attendance\Contracts\DeviceConstraintServiceInterface;
use Modules\Attendance\Contracts\LocationConstraintServiceInterface;
use Modules\Attendance\Contracts\RoleConstraintServiceInterface;
use Modules\Attendance\Contracts\SecurityConstraintServiceInterface;
use Modules\Attendance\Contracts\TimeConstraintServiceInterface;
use Modules\Attendance\Models\AttendanceConstraint;
use Modules\Attendance\Services\AttendanceConstraintService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class BuildTimeRulesWorkHoursTest extends TestCase
{
    public function test_work_day_returns_declared_total_work_hours(): void
    {
        $rules = $this->buildTimeRules($this->constraint(8), '2026-12-28');

        $this->assertSame('work_day', $rules['day_status']);
        $this->assertSame(8.0, $rules['total_work_hours']);
        $this->assertSame('08:00', $rules['periods'][0]['start_time']);
        $this->assertSame('16:00', $rules['periods'][0]['end_time']);
    }

    public function test_work_day_calculates_hours_from_periods_when_undeclared(): void
    {
        $rules = $this->buildTimeRules($this->constraint(null), '2026-12-28');

        $this->assertSame(8.0, $rules['total_work_hours']);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTimeRules(AttendanceConstraint $constraint, string $date): array
    {
        $service = new AttendanceConstraintService(
            $this->createMock(TimeConstraintServiceInterface::class),
            $this->createMock(LocationConstraintServiceInterface::class),
            $this->createMock(DeviceConstraintServiceInterface::class),
            $this->createMock(RoleConstraintServiceInterface::class),
            $this->createMock(BehavioralConstraintServiceInterface::class),
            $this->createMock(SecurityConstraintServiceInterface::class),
            $this->createMock(ComplianceConstraintServiceInterface::class)
        );

        $method = new ReflectionMethod($service, 'buildTimeRules');
        $method->setAccessible(true);

        return $method->invoke($service, $constraint, Carbon::parse($date.' 10:00:00', 'Asia/Riyadh'));
    }

    private function constraint(?float $declaredHours): AttendanceConstraint
    {
        $monday = [
            'enabled' => true,
            'periods' => [
                ['start_time' => '08:00', 'end_time' => '16:00'],
            ],
        ];
        if ($declaredHours !== null) {
            $monday['total_work_hours'] = $declaredHours;
        }

        $constraint = new AttendanceConstraint();
        $constraint->constraint_config = [
            'time_rules' => [
                'weekly_schedule' => [
                    'monday' => $monday,
                ],
            ],
        ];

        return $constraint;
    }
}
