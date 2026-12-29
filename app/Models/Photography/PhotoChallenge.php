<?php

namespace App\Models\Photography;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PhotoChallenge extends Model
{
    protected $fillable = [
        'user_id',
        'title',
        'prompt',
        'focus_area',
        'target_settings',
        'status',
        'photo_id',
        'feedback',
        'goal_met',
        'starts_at',
        'ends_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'target_settings' => 'array',
            'goal_met' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }
}
