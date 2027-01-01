<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Access;

/**
 * Whoever may change a thing may see it: a role with "update" alone would otherwise open a screen that cannot load
 * the row to update. So an API that asks for `list` or `view` also lets in the actions below on the same feature.
 *
 * `create` is not one of them: adding a record says nothing about the records of others.
 * The frontend follows the same rule in lib/permissions/can.ts.
 */
class SeesWhatItChanges
{
    private const CHANGES = [
        'update', 'update-status', 'delete', 'activate', 'export', 'approve', 'reject', 'archive', 'restore', 'assign',
        'share', 'cancel', 'download', 'regenerate',
    ];

    /**
     * @param  list<string>  $names  full permission names
     * @return list<string> the same names, and those that come with them
     */
    public static function names(array $names): array
    {
        $all = $names;
        foreach ($names as $name) {
            $dot = (int) strrpos($name, '.');
            foreach (self::actions(substr($name, $dot + 1)) as $action) {
                $all[] = substr($name, 0, $dot + 1).$action;
            }
        }

        return array_values(array_unique($all));
    }

    /** @return list<string> the other actions that are enough where this one is asked for */
    public static function actions(string $action): array
    {
        return match (strtolower($action)) {
            'list' => ['view', 'show', ...self::CHANGES],
            'view', 'show' => self::CHANGES,
            'admin-list' => ['admin-cancel'],
            default => [],
        };
    }
}
