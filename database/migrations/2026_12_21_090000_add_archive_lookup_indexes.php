<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speeds up GET /folders/contents: the folder-size CTE joins media.file_id and
 * files.folder_id, neither of which was indexed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->addIndex('media', 'file_id');
        $this->addIndex('files', 'folder_id');
    }

    public function down(): void
    {
        foreach ([['media', 'file_id'], ['files', 'folder_id']] as [$table, $column]) {
            if (Schema::hasIndex($table, [$column])) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex([$column]));
            }
        }
    }

    private function addIndex(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $name = "{$table}_{$column}_index";

        // Skip when any index already starts with this column or already uses
        // the default name (prod already had `files_folder_id_index`, which made
        // the first version of this migration fail with a duplicate key error).
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name || ($index['columns'][0] ?? null) === $column) {
                return;
            }
        }

        Schema::table($table, fn (Blueprint $t) => $t->index($column, $name));
    }
};
