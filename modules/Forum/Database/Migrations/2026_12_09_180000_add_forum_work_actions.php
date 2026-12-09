<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_groups', function (Blueprint $table) {
            $table->boolean('allow_polls')->default(true)->after('allow_forward');
            $table->unsignedTinyInteger('max_pins')->default(3)->after('allow_polls');
        });

        Schema::table('forum_messages', function (Blueprint $table) {
            $table->timestamp('pinned_at')->nullable()->after('deleted_at');
            $table->uuid('pinned_by')->nullable()->after('pinned_at');
            $table->timestamp('scheduled_for')->nullable()->after('pinned_by');
            $table->timestamp('dispatched_at')->nullable()->after('scheduled_for');
            $table->timestamp('cancelled_at')->nullable()->after('dispatched_at');
            $table->index(['group_id', 'scheduled_for'], 'forum_messages_scheduled_idx');
        });

        Schema::table('forum_announcements', function (Blueprint $table) {
            $table->boolean('requires_ack')->default(false)->after('notify');
            $table->json('ack_user_ids')->nullable()->after('requires_ack');
            $table->timestamp('scheduled_for')->nullable()->after('ack_user_ids');
            $table->timestamp('dispatched_at')->nullable()->after('scheduled_for');
            $table->timestamp('cancelled_at')->nullable()->after('dispatched_at');
        });

        Schema::create('forum_polls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('message_id')->unique();
            $table->timestamp('closes_at')->nullable();
            $table->timestamps();
            $table->foreign('message_id')->references('id')->on('forum_messages')->onDelete('cascade');
        });

        Schema::create('forum_poll_options', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('poll_id');
            $table->string('label');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
            $table->foreign('poll_id')->references('id')->on('forum_polls')->onDelete('cascade');
        });

        Schema::create('forum_poll_votes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('poll_id');
            $table->uuid('option_id');
            $table->uuid('user_id');
            $table->timestamps();
            $table->unique(['poll_id', 'user_id'], 'forum_poll_votes_user_unique');
            $table->foreign('poll_id')->references('id')->on('forum_polls')->onDelete('cascade');
            $table->foreign('option_id')->references('id')->on('forum_poll_options')->onDelete('cascade');
        });

        Schema::create('forum_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('group_id');
            $table->uuid('created_by');
            $table->uuid('assignee_id');
            $table->string('title');
            $table->text('body')->nullable();
            $table->json('message_ids');
            $table->timestamp('due_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['group_id', 'status'], 'forum_tasks_group_status_idx');
            $table->foreign('group_id')->references('id')->on('forum_groups')->onDelete('cascade');
        });

        Schema::create('forum_message_reminders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('group_id');
            $table->uuid('message_id');
            $table->uuid('created_by');
            $table->uuid('user_id');
            $table->timestamp('remind_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['remind_at', 'sent_at'], 'forum_reminders_due_idx');
            $table->foreign('message_id')->references('id')->on('forum_messages')->onDelete('cascade');
        });

        Schema::create('forum_announcement_acks', function (Blueprint $table) {
            $table->uuid('announcement_id');
            $table->uuid('user_id');
            $table->timestamp('acknowledged_at')->useCurrent();
            $table->primary(['announcement_id', 'user_id']);
            $table->foreign('announcement_id')->references('id')->on('forum_announcements')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_announcement_acks');
        Schema::dropIfExists('forum_message_reminders');
        Schema::dropIfExists('forum_tasks');
        Schema::dropIfExists('forum_poll_votes');
        Schema::dropIfExists('forum_poll_options');
        Schema::dropIfExists('forum_polls');

        Schema::table('forum_announcements', function (Blueprint $table) {
            $table->dropColumn(['requires_ack', 'ack_user_ids', 'scheduled_for', 'dispatched_at', 'cancelled_at']);
        });

        Schema::table('forum_messages', function (Blueprint $table) {
            $table->dropIndex('forum_messages_scheduled_idx');
            $table->dropColumn(['pinned_at', 'pinned_by', 'scheduled_for', 'dispatched_at', 'cancelled_at']);
        });

        Schema::table('forum_groups', function (Blueprint $table) {
            $table->dropColumn(['allow_polls', 'max_pins']);
        });
    }
};
