<?php

declare(strict_types=1);

namespace Modules\Attendance\Tests\Unit\Support;

use Modules\Attendance\Support\FlexibleWorkDay;
use PHPUnit\Framework\TestCase;

class FlexibleWorkDayTest extends TestCase
{
    public function test_required_minutes_use_declared_total_work_hours(): void
    {
        $minutes = FlexibleWorkDay::requiredMinutesFromWorkRules([
            'total_work_hours' => 8,
            'all_work_periods' => [
                ['start_time' => '08:00', 'end_time' => '16:00'],
            ],
        ]);

        $this->assertSame(480, $minutes);
    }

    public function test_required_minutes_fall_back_to_period_span_when_hours_are_blank(): void
    {
        $minutes = FlexibleWorkDay::requiredMinutesFromWorkRules([
            'total_work_hours' => '',
            'all_work_periods' => [
                ['start_time' => '08:00', 'end_time' => '16:00'],
            ],
        ]);

        $this->assertSame(480, $minutes);
    }

    public function test_apply_to_work_rules_keeps_the_constraint_shift_times(): void
    {
        $rules = FlexibleWorkDay::applyToWorkRules(
            [
                'day_status' => 'work_day',
                'total_work_hours' => '',
                'all_work_periods' => [
                    ['start_time' => '08:00', 'end_time' => '16:00'],
                ],
                'current_work_period' => ['start_time' => '08:00', 'end_time' => '16:00'],
            ],
            '2026-12-28',
            'Asia/Riyadh'
        );

        $this->assertSame('08:00', $rules['all_work_periods'][0]['start_time']);
        $this->assertSame('16:00', $rules['all_work_periods'][0]['end_time']);
        $this->assertSame(8.0, $rules['all_work_periods'][0]['total_work_hours']);
        $this->assertSame('flexible', $rules['all_work_periods'][0]['attendance_type']);
        $this->assertSame(480, $rules['flexible_required_work_minutes']);
        $this->assertSame('08:00', $rules['current_work_period']['start_time']);
        $this->assertSame('16:00', $rules['current_work_period']['end_time']);
    }
}
