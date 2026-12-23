<?php

namespace App\Models\Digest;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PeriodDigest extends Model
{
    protected $fillable = [
        'user_id',
        'period_type',
        'period_key',
        'headline',
        'summary',
        'generated_at',
    ];

    protected $casts = [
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
