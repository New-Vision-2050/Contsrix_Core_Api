<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * users and company_users_companies are joined to company_users on
 * global_company_user_id (+ company_id) by almost every employee list
 * (eager loads and the whereHas filters of the HR records list), but neither
 * column was indexed, so each lookup scanned the whole table.
 */
return new class extends Migration
{
    private array $indexes = [
        'users' => [
            'users_global_company_user_id_company_id_index' => ['global_company_user_id', 'company_id'],
            'users_company_id_index' => ['company_id'],
        ],
        'company_users_companies' => [
            'cuc_global_company_user_id_company_id_index' => ['global_company_user_id', 'company_id'],
            'cuc_company_id_role_index' => ['company_id', 'role'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name) || Schema::hasIndex($table, $columns)) {
                    continue;
                }

                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }
};
