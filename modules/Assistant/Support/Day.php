<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Carbon\CarbonImmutable;
use Modules\Assistant\Profiles\Values;

/** Days as the model may write them. The server works out the date: small models get it wrong. */
final class Day
{
    /** A weekday is the next one after today. */
    public const COMING = ['today', 'tomorrow', 'saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday'];

    /** @param list<string> $words from today, yesterday, tomorrow and the weekdays */
    public static function rule(array $words): string
    {
        return 'regex:/^('.implode('|', $words).'|\d{4}-\d{2}-\d{2})$/';
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(getTimeZoneBranchByRequest());
    }

    public static function forPeople(string $day, bool $withYear = false): string
    {
        return CarbonImmutable::parse($day)->locale(app()->getLocale())->isoFormat($withYear ? 'dddd D MMMM YYYY' : 'dddd D MMMM');
    }

    /** "From 14 January": the coming one. Null without a date, or a day and the name of a month. */
    public static function in(string $text): ?string
    {
        if (preg_match('/(?<!\d)20\d\d-\d\d-\d\d(?!\d)/', Words::plain($text), $found) && strtotime($found[0]) !== false) {
            return $found[0];
        }
        preg_match_all('/(?<![\d\/-])(\d{1,2})\s+(?:من\s+)?(\p{L}{3,})/u', Words::plain($text), $found, PREG_SET_ORDER);
        foreach ($found as [, $day, $month]) {
            foreach ([self::today()->year, self::today()->year + 1] as $year) {
                [$date, $isWhole] = Values::date("{$day} {$month} {$year}") ?? [null, false];
                if ($isWhole && $date >= self::today()->toDateString()) {
                    return $date;
                }
            }
        }

        return null;
    }

    public static function resolve(string $day): string
    {
        return match ($day) {
            'today' => self::today()->toDateString(),
            'yesterday' => self::today()->subDay()->toDateString(),
            'tomorrow' => self::today()->addDay()->toDateString(),
            default => in_array($day, self::COMING, true) ? self::today()->next($day)->toDateString() : $day,
        };
    }
}
