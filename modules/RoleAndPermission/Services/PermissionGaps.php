<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Services;

use Illuminate\Support\Facades\DB;

/**
 * For every feature: how many people can open it, and how many of them miss each of its actions.
 *
 * Read it before a release that starts hiding buttons: the numbers are the people who will no longer see them.
 * Counts only, no names or ids.
 */
class PermissionGaps
{
    /**
     * @param  int|null  $activeDays  count only the people who used the system in the last days
     * @return array<string, array{people: int, missing: array<string, int>}> feature => counts
     */
    public function run(?int $activeDays = null): array
    {
        $holders = $this->holders($activeDays);

        $actions = [];
        foreach ((array) config('permissions.permissions', []) as $name) {
            $dot = strrpos($name, '.');
            $actions[substr($name, 0, $dot)][substr($name, $dot + 1)] = $holders[$name] ?? [];
        }

        $gaps = [];
        foreach ($actions as $feature => $byAction) {
            $people = ($byAction['list'] ?? []) + ($byAction['view'] ?? []);
            $missing = [];
            foreach ($byAction as $action => $who) {
                $missing[$action] = count(array_diff_key($people, $who));
            }
            $missing = array_filter($missing);
            if ($missing !== []) {
                $gaps[$feature] = ['people' => count($people), 'missing' => $missing];
            }
        }

        return $gaps;
    }

    /**
     * People who hold any of the first permissions and none of the second ones.
     *
     * @param  array<string, array{list<string>, list<string>}>  $pairs  label => [keys they hold, keys they may miss]
     * @return array<string, array{people: int, missing: int}>
     */
    public function pairs(array $pairs, ?int $activeDays = null): array
    {
        $holders = $this->holders($activeDays);
        $config = (array) config('permissions.permissions', []);
        $people = function (array $keys) use ($holders, $config): array {
            $all = [];
            foreach ($keys as $key) {
                $name = $config[$key] ?? throw new \InvalidArgumentException("No permission has the key {$key}.");
                $all += $holders[$name] ?? [];
            }

            return $all;
        };

        return array_map(function (array $pair) use ($people) {
            $held = $people($pair[0]);

            return ['people' => count($held), 'missing' => count(array_diff_key($held, $people($pair[1])))];
        }, $pairs);
    }

    /** How many people hold any permission at all. */
    public function everyone(?int $activeDays = null): int
    {
        return count(array_replace([], ...array_values($this->holders($activeDays))));
    }

    /** @return array<string, array<string, true>> permission name => the people who hold it, through a role or directly */
    private function holders(?int $activeDays): array
    {
        $active = fn ($query, string $userColumn) => $query
            ->join('permissions', 'permissions.id', '=', 'permission_id')
            ->join('users', 'users.id', '=', $userColumn)
            ->where('permissions.status', 1)
            ->whereNull('users.deleted_at')
            ->when($activeDays, fn ($query) => $query->whereExists(fn ($log) => $log->from('api_request_logs')
                ->whereColumn('api_request_logs.user_id', 'users.id')
                ->where('api_request_logs.created_at', '>=', now()->subDays($activeDays))))
            ->distinct();

        $rows = $active(DB::table('model_has_roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'model_has_roles.role_id'), 'model_uuid')
            ->get(['permissions.name', 'users.id'])
            ->concat($active(DB::table('model_has_permissions'), 'model_uuid')->get(['permissions.name', 'users.id']));

        $holders = [];
        foreach ($rows as $row) {
            $holders[$row->name][$row->id] = true;
        }

        return $holders;
    }
}
