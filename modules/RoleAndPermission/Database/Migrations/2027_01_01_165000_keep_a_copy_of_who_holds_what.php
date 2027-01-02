<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The next migrations give new permissions to roles and packages, and that can't be rolled back. These copies show what
 * everyone held before them. Drop them by hand once nobody needs to look.
 */
return new class extends Migration
{
    private const TABLES = ['permissions', 'role_has_permissions', 'package_permission', 'model_has_permissions', 'project_permissions', 'project_role_permissions'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasTable("before_2027_{$table}")) {
                DB::statement("CREATE TABLE before_2027_{$table} AS SELECT * FROM {$table}");
            }
        }
    }

    /** The copies stay: without them nothing would say what was added. */
    public function down(): void {}
};
