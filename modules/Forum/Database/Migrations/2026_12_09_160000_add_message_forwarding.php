<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_groups', function (Blueprint $table) {
            $table->boolean('allow_forward')->default(true)->after('allow_reactions');
        });

        Schema::table('forum_messages', function (Blueprint $table) {
            $table->string('forwarded_from_name')->nullable()->after('body');
            $table->string('forwarded_from_group')->nullable()->after('forwarded_from_name');
        });
    }

    public function down(): void
    {
        Schema::table('forum_messages', function (Blueprint $table) {
            $table->dropColumn(['forwarded_from_name', 'forwarded_from_group']);
        });

        Schema::table('forum_groups', function (Blueprint $table) {
            $table->dropColumn('allow_forward');
        });
    }
};
