<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slow_requests', function (Blueprint $table) {
            $table->id();
            $table->string('method', 10);
            $table->string('route', 255);
            $table->string('path', 500)->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('db_ms')->default(0);
            $table->unsignedInteger('query_count')->default(0);
            $table->text('top_repeated_sql')->nullable();
            $table->unsignedInteger('top_repeated_count')->default(0);
            $table->unsignedInteger('top_repeated_ms')->default(0);
            $table->string('company_id', 64)->nullable();
            $table->string('user_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['route', 'created_at']);
            $table->index(['company_id', 'created_at']);
        });

        Schema::create('slow_queries', function (Blueprint $table) {
            $table->id();
            $table->string('route', 255)->nullable();
            $table->char('sql_hash', 32);
            $table->text('sql');
            $table->unsignedInteger('duration_ms');
            $table->string('connection', 64)->nullable();
            $table->string('company_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['sql_hash', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slow_queries');
        Schema::dropIfExists('slow_requests');
    }
};
