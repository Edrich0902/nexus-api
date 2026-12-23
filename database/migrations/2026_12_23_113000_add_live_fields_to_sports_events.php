<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sports_events', function (Blueprint $table) {
            $table->boolean('is_live')->default(false)->after('status');
            $table->string('live_clock', 32)->nullable()->after('is_live');
            $table->index('is_live');
        });
    }

    public function down(): void
    {
        Schema::table('sports_events', function (Blueprint $table) {
            $table->dropIndex(['is_live']);
            $table->dropColumn(['is_live', 'live_clock']);
        });
    }
};
