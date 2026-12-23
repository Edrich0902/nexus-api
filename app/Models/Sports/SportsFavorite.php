<?php

namespace App\Models\Sports;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SportsFavorite extends Model
{
    protected $fillable = [
        'user_id',
        'kind',
        'sport_slug',
        'name',
        'badge_url',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
