<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_groups', function (Blueprint $table) {
            $table->boolean('allow_reactions')->default(true)->after('allow_files');
        });

        Schema::create('forum_message_reactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('message_id');
            $table->uuid('user_id');
            $table->string('emoji', 16);
            $table->timestamps();

            $table->unique(['message_id', 'user_id', 'emoji'], 'forum_reactions_message_user_emoji');
            $table->index('message_id', 'forum_reactions_message_idx');
            $table->foreign('message_id')->references('id')->on('forum_messages')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_message_reactions');

        Schema::table('forum_groups', function (Blueprint $table) {
            $table->dropColumn('allow_reactions');
        });
    }
};
