<?php

declare(strict_types=1);

namespace Modules\Assistant\Support;

use Carbon\CarbonImmutable;

/** Days as the model may write them. The server works out the date: small models get it wrong. */
final class Day
{
    /** @param list<string> $words from today, yesterday, tomorrow */
    public static function rule(array $words): string
    {
        return 'regex:/^('.implode('|', $words).'|\d{4}-\d{2}-\d{2})$/';
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(getTimeZoneBranchByRequest());
    }

    public static function forPeople(string $day): string
    {
        return CarbonImmutable::parse($day)->locale(app()->getLocale())->isoFormat('dddd D MMMM');
    }

    public static function resolve(string $day): string
    {
        return match ($day) {
            'today' => self::today()->toDateString(),
            'yesterday' => self::today()->subDay()->toDateString(),
            'tomorrow' => self::today()->addDay()->toDateString(),
            default => $day,
        };
    }
}
