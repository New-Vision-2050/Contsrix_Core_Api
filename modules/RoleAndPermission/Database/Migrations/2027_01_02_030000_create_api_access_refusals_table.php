<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_access_refusals', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('route', 190);
            $table->string('kind', 10);
            $table->boolean('blocked');
            $table->string('user_id', 36)->default('');
            $table->string('company_id', 36)->default('');
            $table->string('program', 40);
            $table->unsignedInteger('hits')->default(1);
            $table->timestamps();
            $table->unique(['day', 'route', 'kind', 'blocked', 'user_id', 'program'], 'api_access_refusals_line');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_access_refusals');
    }
};
