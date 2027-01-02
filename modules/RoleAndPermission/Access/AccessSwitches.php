<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

use Closure;

/**
 * The two checks can be off: the rules of who may call an API, and the records of other companies. While one is off, nobody is
 * refused and no list gets shorter. Code that limits an answer asks here first.
 */
class AccessSwitches
{
    private const RULES = 'api_access.enforced';

    private const COMPANIES = 'company_records.enforced';

    public static function rules(): bool
    {
        return (bool) config(self::RULES, true);
    }

    public static function companies(): bool
    {
        return (bool) config(self::COMPANIES, true);
    }

    /** For a limit that keeps an answer both in the company and in the caller's projects. */
    public static function any(): bool
    {
        return self::rules() || self::companies();
    }

    /** What a check would say if both were on. */
    public static function asIfOn(Closure $check): mixed
    {
        $now = [self::RULES => self::rules(), self::COMPANIES => self::companies()];
        config([self::RULES => true, self::COMPANIES => true]);

        try {
            return $check();
        } finally {
            config($now);
        }
    }
}
