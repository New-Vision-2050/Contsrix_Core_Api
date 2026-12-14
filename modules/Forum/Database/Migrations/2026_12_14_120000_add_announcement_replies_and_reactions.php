<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_announcement_replies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('announcement_id');
            $table->uuid('user_id');
            $table->text('body');
            $table->timestamps();

            $table->index(['announcement_id', 'created_at'], 'forum_announcement_replies_idx');
            $table->foreign('announcement_id')->references('id')->on('forum_announcements')->onDelete('cascade');
        });

        Schema::create('forum_announcement_reactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('announcement_id');
            $table->uuid('user_id');
            $table->string('emoji', 16);
            $table->timestamps();

            $table->unique(['announcement_id', 'user_id', 'emoji'], 'forum_announcement_reactions_unique');
            $table->index('announcement_id', 'forum_announcement_reactions_idx');
            $table->foreign('announcement_id')->references('id')->on('forum_announcements')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_announcement_reactions');
        Schema::dropIfExists('forum_announcement_replies');
    }
};
