<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spotify_tracks', function (Blueprint $table) {
            $table->unsignedSmallInteger('release_year')->nullable()->index()->after('album_image_url');
        });
    }

    public function down(): void
    {
        Schema::table('spotify_tracks', function (Blueprint $table) {
            $table->dropIndex(['release_year']);
            $table->dropColumn('release_year');
        });
    }
};
