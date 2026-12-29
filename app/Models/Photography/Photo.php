<?php

namespace App\Models\Photography;

use App\Models\Media\MediaAsset;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Photo extends Model
{
    protected $fillable = [
        'user_id',
        'parent_photo_id',
        'media_asset_id',
        'cloudinary_public_id',
        'url',
        'thumb_url',
        'width',
        'height',
        'title',
        'caption',
        'taken_at',
        'camera_make',
        'camera_model',
        'lens',
        'focal_length',
        'aperture',
        'shutter_speed',
        'iso',
        'edit_params',
        'ai_feedback',
        'ai_analyzed_at',
        'is_featured',
    ];

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'iso' => 'integer',
            'taken_at' => 'datetime',
            'edit_params' => 'array',
            'ai_feedback' => 'array',
            'ai_analyzed_at' => 'datetime',
            'is_featured' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class);
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(PhotoCollection::class, 'photo_collection_photo');
    }

    public function parentPhoto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_photo_id');
    }

    public function retries(): HasMany
    {
        return $this->hasMany(self::class, 'parent_photo_id');
    }
}
