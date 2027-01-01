<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permission_removals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name')->index();
            $table->json('permission');
            $table->json('holders');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('restored_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_removals');
    }
};
