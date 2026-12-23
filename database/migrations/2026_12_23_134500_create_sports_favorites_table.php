<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sports_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // 'team' | 'league'
            $table->string('sport_slug', 32);
            $table->string('name', 120);
            $table->string('badge_url', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'kind', 'sport_slug', 'name'], 'sports_fav_user_kind_sport_name_unique');
            $table->index(['user_id', 'sport_slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sports_favorites');
    }
};
