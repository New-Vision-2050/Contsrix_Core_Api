<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id')->index();
            $table->uuid('conversation_id')->index();
            $table->uuid('turn_id')->unique();
            $table->string('tool', 64);
            $table->string('status', 16);
            $table->json('arguments');
            $table->json('card');
            $table->string('fingerprint', 64);
            $table->string('message', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_actions');
    }
};
