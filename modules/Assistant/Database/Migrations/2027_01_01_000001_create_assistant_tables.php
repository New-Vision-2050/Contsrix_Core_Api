<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('title');
            $table->timestamps();
            $table->index(['user_id', 'company_id', 'updated_at']);
        });

        // One question of the user and everything done to answer it.
        Schema::create('assistant_turns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id')->index();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('token_hash', 64)->unique();
            $table->string('status', 16);
            $table->timestamp('expires_at')->nullable();
            $table->string('provider', 32);
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->index(['company_id', 'created_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->uuid('turn_id')->index();
            $table->string('role', 16);
            $table->text('content');
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->unique(['conversation_id', 'position']);
        });

        // Every operation the assistant asked for, allowed or refused. Rows are never changed.
        Schema::create('assistant_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->uuid('turn_id')->index();
            $table->string('tool', 64);
            $table->string('outcome', 16);
            $table->string('reason')->nullable();
            $table->json('arguments');
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->nullable();
            $table->index(['company_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_events');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_turns');
        Schema::dropIfExists('assistant_conversations');
    }
};
