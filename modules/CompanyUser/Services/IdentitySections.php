<?php

declare(strict_types=1);

namespace Modules\CompanyUser\Services;

use App\Http\Middleware\PermissionMiddleware;
use Modules\RoleAndPermission\Access\HeldPermissions;
use Modules\User\Models\User;

/**
 * The passport, the residence permit and the other papers of a person share one API, and each is a section of the profile
 * with its own permission. USER_PROFILE_IDENTITY_* is all of them.
 */
class IdentitySections
{
    /** The start of the section's fields: passport, passport_start_date, file_passport */
    private const PERMISSIONS = [
        'passport' => 'PROFILE_PASSPORT_INFO',
        'identity' => null,
        'border_number' => 'PROFILE_BORDER_NUMBER',
        'entry_number' => 'PROFILE_RESIDENCE_INFO',
        'work_permit' => 'PROFILE_WORK_LICENSE',
        'industrial_safety' => null,
    ];

    public function __construct(private readonly HeldPermissions $held) {}

    /**
     * The fields among these that the user may not see or change.
     *
     * @param  list<string>  $fields
     * @param  string  $action  VIEW or UPDATE
     * @return list<string>
     */
    public function closed(User $user, array $fields, string $action): array
    {
        if (PermissionMiddleware::isSuperAdmin($user) || $this->held->any($user, ["USER_PROFILE_IDENTITY_{$action}"])) {
            return [];
        }

        $open = array_filter(self::PERMISSIONS, fn (?string $key) => $key !== null && $this->held->any($user, ["{$key}_{$action}"]));

        return array_values(array_filter($fields, function (string $field) use ($open) {
            $section = self::sectionOf($field);

            return $section !== null && ! isset($open[$section]);
        }));
    }

    private static function sectionOf(string $field): ?string
    {
        $field = str_starts_with($field, 'file_') ? substr($field, 5) : $field;
        foreach (array_keys(self::PERMISSIONS) as $section) {
            if (str_starts_with($field, $section)) {
                return $section;
            }
        }

        return null;
    }
}
