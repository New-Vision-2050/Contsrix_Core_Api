<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GET /audits/activity-log?type=deleted walked the primary key backwards until it found
 * enough rows of that (rare) event: ~2.4s on production. With (event, id) it reads just
 * the newest rows of that event.
 */
return new class extends Migration
{
    private const INDEX = 'audits_event_id_index';

    public function up(): void
    {
        if (Schema::hasIndex('audits', self::INDEX)) {
            return;
        }

        Schema::table('audits', function (Blueprint $table) {
            $table->index(['event', 'id'], self::INDEX);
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
