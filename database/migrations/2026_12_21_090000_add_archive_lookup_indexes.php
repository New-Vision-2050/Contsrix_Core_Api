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

        if (Schema::hasIndex($table, [$column])) {
            return;
        }

        Schema::table($table, fn (Blueprint $t) => $t->index($column));
    }
};
