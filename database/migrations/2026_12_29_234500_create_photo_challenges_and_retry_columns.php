<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_challenges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('prompt');
            $table->string('focus_area', 60)->default('general');
            $table->json('target_settings')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('photo_id')->nullable()->constrained('photos')->nullOnDelete();
            $table->text('feedback')->nullable();
            $table->boolean('goal_met')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'ends_at']);
        });

        Schema::table('photos', function (Blueprint $table): void {
            $table->foreignId('parent_photo_id')->nullable()->after('user_id')->constrained('photos')->nullOnDelete();
            $table->index(['user_id', 'parent_photo_id']);
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_photo_id');
        });
        Schema::dropIfExists('photo_challenges');
    }
};
