<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GET /audits?user=... filters by user_id and sorts by created_at. The existing
 * (user_id, user_type) index made MySQL read and sort every audit of that user
 * (2-8s on production); this index lets it read just the requested page.
 */
return new class extends Migration
{
    private const INDEX = 'audits_user_id_created_at_index';

    public function up(): void
    {
        if (Schema::hasIndex('audits', self::INDEX)) {
            return;
        }

        Schema::table('audits', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (!Schema::hasIndex('audits', self::INDEX)) {
            return;
        }

        Schema::table('audits', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
