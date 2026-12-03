<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_messages', function (Blueprint $table) {
            $table->uuid('reply_to_id')->nullable()->after('sender_id');
            $table->timestamp('edited_at')->nullable()->after('duration_seconds');
            $table->timestamp('deleted_at')->nullable()->after('edited_at');

            $table->index('reply_to_id', 'forum_messages_reply_idx');
            $table->foreign('reply_to_id')
                ->references('id')
                ->on('forum_messages')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('forum_messages', function (Blueprint $table) {
            $table->dropForeign(['reply_to_id']);
            $table->dropIndex('forum_messages_reply_idx');
            $table->dropColumn(['reply_to_id', 'edited_at', 'deleted_at']);
        });
    }
};
