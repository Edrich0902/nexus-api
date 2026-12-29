<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->string('cloudinary_public_id', 255);
            $table->string('url', 500);
            $table->string('thumb_url', 500)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('title', 160)->nullable();
            $table->text('caption')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->string('camera_make', 80)->nullable();
            $table->string('camera_model', 120)->nullable();
            $table->string('lens', 120)->nullable();
            $table->string('focal_length', 40)->nullable();
            $table->string('aperture', 40)->nullable();
            $table->string('shutter_speed', 40)->nullable();
            $table->unsignedInteger('iso')->nullable();
            $table->json('edit_params')->nullable();
            $table->json('ai_feedback')->nullable();
            $table->timestamp('ai_analyzed_at')->nullable();
            $table->boolean('is_featured')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'is_featured']);
            $table->index(['user_id', 'camera_model']);
            $table->index(['user_id', 'taken_at']);
        });

        Schema::create('photo_collection_photo', function (Blueprint $table): void {
            $table->foreignId('photo_collection_id')->constrained('photo_collections')->cascadeOnDelete();
            $table->foreignId('photo_id')->constrained('photos')->cascadeOnDelete();
            $table->primary(['photo_collection_id', 'photo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_collection_photo');
        Schema::dropIfExists('photos');
        Schema::dropIfExists('photo_collections');
    }
};
