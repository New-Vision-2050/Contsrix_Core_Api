<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('slow_requests', 'sampled')) {
            return;
        }

        Schema::table('slow_requests', function (Blueprint $table) {
            // true: stored by random sampling (performance.sample_percent), not because it was slow.
            $table->boolean('sampled')->default(false)->after('user_id');
            $table->index(['sampled', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('slow_requests', function (Blueprint $table) {
            $table->dropIndex(['sampled', 'created_at']);
            $table->dropColumn('sampled');
        });
    }
};
