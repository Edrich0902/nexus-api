<?php

namespace App\Models\Digest;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WeeklyDigest extends Model
{
    protected $fillable = [
        'user_id',
        'week_start',
        'week_end',
        'headline',
        'summary',
        'generated_at',
    ];

    protected $casts = [
        'week_start' => 'date:Y-m-d',
        'week_end' => 'date:Y-m-d',
        'summary' => 'array',
        'generated_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
