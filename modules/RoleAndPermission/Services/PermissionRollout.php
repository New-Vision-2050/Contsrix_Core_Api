<?php

declare(strict_types=1);

namespace Modules\RoleAndPermission\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds and removes company permissions without changing what people can do today.
 *
 * - A new permission goes to every role and package that holds one of the permissions it takes over from, never to a
 *   person directly: people get their permissions from their role.
 *   The package matters: a company's roles lose every permission that its packages don't hold.
 * - A removed permission is first written down with everyone who held it, so it can be put back.
 */
class PermissionRollout
{
    /** table => the columns that say who holds the permission */
    private const HOLDERS = [
        'role_has_permissions' => ['role_id'],
        'package_permission' => ['package_id'],
        'model_has_permissions' => ['model_type', 'model_uuid', 'company_id'],
    ];

    private const RECEIVERS = ['role_has_permissions', 'package_permission'];

    private const REMOVALS = 'permission_removals';

    /**
     * @param  array<string, list<string>>  $permissions  key of the permission => keys or names it takes over from
     * @return array<string, array<string, int>> key => how many roles and packages got it
     */
    public function add(array $permissions): array
    {
        $config = (array) config('permissions.permissions', []);

        // A new database has no permissions yet: the seeder adds them all.
        if (! DB::table('permissions')->exists()) {
            return [];
        }

        $given = DB::transaction(function () use ($permissions, $config) {
            $given = [];
            foreach ($permissions as $key => $from) {
                $name = $config[$key] ?? throw new \InvalidArgumentException("No permission has the key {$key}.");
                $id = $this->firstOrCreate($name, $key);
                $sources = DB::table('permissions')
                    ->whereIn('name', array_map(fn (string $source) => $config[$source] ?? $source, $from))
                    ->pluck('id');

                foreach (self::RECEIVERS as $table) {
                    $given[$key][$table] = $this->copyHolders($table, self::HOLDERS[$table], $id, $sources->all());
                }
            }

            return $given;
        });
        $this->forgetCache();

        return $given;
    }

    /**
     * @param  list<string>  $names  full permission names
     * @return int how many permissions were removed
     */
    public function remove(array $names): int
    {
        $used = array_intersect($names, (array) config('permissions.permissions', []));
        if ($used !== []) {
            throw new \InvalidArgumentException('Still in the config: '.implode(', ', $used));
        }

        $rows = DB::table('permissions')->whereIn('name', $names)->get();
        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                $holders = [];
                foreach (array_keys(self::HOLDERS) as $table) {
                    $holders[$table] = DB::table($table)->where('permission_id', $row->id)->get()->all();
                }
                DB::table(self::REMOVALS)->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $row->name,
                    'permission' => json_encode($row, JSON_THROW_ON_ERROR),
                    'holders' => json_encode($holders, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
            DB::table('permissions')->whereIn('id', $rows->pluck('id'))->delete();
        });
        $this->forgetCache();

        return $rows->count();
    }

    /**
     * Put removed permissions back, with the roles, packages and users that held them and still exist.
     *
     * @param  list<string>  $names
     * @return list<string> the names that were put back
     */
    public function restore(array $names): array
    {
        $back = [];
        DB::transaction(function () use ($names, &$back) {
            foreach (DB::table(self::REMOVALS)->whereIn('name', $names)->whereNull('restored_at')->get() as $removal) {
                $row = json_decode($removal->permission, true, flags: JSON_THROW_ON_ERROR);
                if (! DB::table('permissions')->where('id', $row['id'])->exists()) {
                    DB::table('permissions')->insert($row);
                }
                foreach (json_decode($removal->holders, true, flags: JSON_THROW_ON_ERROR) as $table => $holders) {
                    foreach (array_chunk($this->stillThere($table, $holders), 500) as $chunk) {
                        DB::table($table)->insertOrIgnore($chunk);
                    }
                }
                DB::table(self::REMOVALS)->where('id', $removal->id)->update(['restored_at' => now()]);
                $back[] = $removal->name;
            }
        });
        $this->forgetCache();

        return $back;
    }

    private function firstOrCreate(string $name, string $key): string
    {
        $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'api')->value('id');
        if ($id !== null) {
            return $id;
        }

        $id = (string) Str::uuid();
        DB::table('permissions')->insert([
            'id' => $id, 'name' => $name, 'key' => $key, 'guard_name' => 'api', 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $sources
     */
    private function copyHolders(string $table, array $columns, string $permissionId, array $sources): int
    {
        $holders = fn (array $ids) => DB::table($table)->whereIn('permission_id', $ids)->distinct()->get($columns)
            ->keyBy(fn (object $row) => implode('|', (array) $row));

        $missing = $holders($sources)->diffKeys($holders([$permissionId]))
            ->map(fn (object $row) => ['permission_id' => $permissionId, ...(array) $row])
            ->values();
        foreach ($missing->chunk(500) as $chunk) {
            DB::table($table)->insert($chunk->all());
        }

        return $missing->count();
    }

    /**
     * Roles and packages may have been deleted since.
     *
     * @param  list<array<string, mixed>>  $holders
     * @return list<array<string, mixed>>
     */
    private function stillThere(string $table, array $holders): array
    {
        $owner = ['role_has_permissions' => ['roles', 'role_id'], 'package_permission' => ['packages', 'package_id']][$table] ?? null;
        if ($owner === null || $holders === []) {
            return $holders;
        }
        $ids = DB::table($owner[0])->whereIn('id', array_column($holders, $owner[1]))->pluck('id')->flip();

        return array_values(array_filter($holders, fn (array $holder) => $ids->has($holder[$owner[1]])));
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
