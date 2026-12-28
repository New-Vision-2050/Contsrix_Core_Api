<?php

declare(strict_types=1);

namespace Modules\Attendance\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Marks a work day as flexible while keeping the constraint's scheduled shift
 * times on the payload. Clock-in still uses the calendar-day window.
 */
final class FlexibleWorkDay
{
    public const DEFAULT_REQUIRED_MINUTES = 540; // 9 hours

    /**
     * @param  array<string, mixed>  $workRules
     * @return array<string, mixed>
     */
    public static function applyToWorkRules(array $workRules, string $date, string $timezone): array
    {
        $workRules['attendance_type'] = AttendanceType::FLEXIBLE;

        if (($workRules['day_status'] ?? null) !== 'work_day') {
            return $workRules;
        }

        $requiredMinutes = self::requiredMinutesFromWorkRules($workRules);
        $hours = round($requiredMinutes / 60, 2);

        $periods = [];
        foreach ($workRules['all_work_periods'] ?? [] as $period) {
            if (! is_array($period)) {
                continue;
            }
            $period['date'] = $period['date'] ?? $date;
            $period['attendance_type'] = AttendanceType::FLEXIBLE;
            $period['total_work_hours'] = $hours;
            $periods[] = $period;
        }

        $workRules['all_work_periods'] = $periods;
        if ($periods !== []) {
            $first = $periods[0];
            $workRules['current_work_period'] = is_array($workRules['current_work_period'] ?? null)
                ? array_merge($workRules['current_work_period'], [
                    'attendance_type' => AttendanceType::FLEXIBLE,
                    'total_work_hours' => $hours,
                ])
                : $first;
            $workRules['active_or_next_period'] = is_array($workRules['active_or_next_period'] ?? null)
                ? array_merge($workRules['active_or_next_period'], [
                    'attendance_type' => AttendanceType::FLEXIBLE,
                    'total_work_hours' => $hours,
                ])
                : $first;
        }
        $workRules['early_clock_in_minutes'] = 0;
        $workRules['early_clock_in_rules'] = [
            'prevent_early_clock_in' => false,
            'early_period' => 0,
            'early_unit' => 'minutes',
        ];
        $workRules['can_clock_in_before_minutes'] = null;
        $workRules['flexible_required_work_minutes'] = $requiredMinutes;
        $workRules['total_work_hours'] = $hours;

        return $workRules;
    }

    /**
     * @param  array<string, mixed>  $workRules
     */
    public static function requiredMinutesFromWorkRules(array $workRules): int
    {
        if (isset($workRules['flexible_required_work_minutes']) && is_numeric($workRules['flexible_required_work_minutes'])) {
            return max(1, (int) $workRules['flexible_required_work_minutes']);
        }

        $hours = $workRules['total_work_hours'] ?? null;
        if (is_numeric($hours) && (float) $hours > 0) {
            return max(1, (int) round((float) $hours * 60));
        }

        $periods = $workRules['all_work_periods'] ?? [];
        if (is_array($periods)) {
            $fromPeriods = 0;
            foreach ($periods as $period) {
                if (! is_array($period)) {
                    continue;
                }
                if (isset($period['total_work_hours']) && is_numeric($period['total_work_hours']) && (float) $period['total_work_hours'] > 0) {
                    return max(1, (int) round((float) $period['total_work_hours'] * 60));
                }
                $fromPeriods += self::minutesBetween(
                    isset($period['start_time']) ? (string) $period['start_time'] : null,
                    isset($period['end_time']) ? (string) $period['end_time'] : null,
                    (bool) ($period['extends_to_next_day'] ?? false)
                );
            }
            if ($fromPeriods > 0) {
                return $fromPeriods;
            }
        }

        return self::DEFAULT_REQUIRED_MINUTES;
    }

    private static function minutesBetween(?string $startTime, ?string $endTime, bool $extendsToNextDay): int
    {
        if ($startTime === null || $endTime === null || $startTime === '' || $endTime === '') {
            return 0;
        }

        $start = self::timeToMinutes($startTime);
        $end = self::timeToMinutes($endTime);
        if ($start === null || $end === null) {
            return 0;
        }

        if ($extendsToNextDay || $end <= $start) {
            $end += 24 * 60;
        }

        return max(0, $end - $start);
    }

    private static function timeToMinutes(string $time): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return null;
        }

        return ((int) $matches[1] * 60) + (int) $matches[2];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function dayBounds(string $date, string $timezone): array
    {
        $start = Carbon::parse($date.' 00:00:00', $timezone);
        $end = Carbon::parse($date.' 23:59:59', $timezone);

        return [$start, $end];
    }

    public static function dayStartImmutable(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' 00:00:00', $timezone);
    }

    public static function dayEndImmutable(string $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' 23:59:59', $timezone);
    }
}
