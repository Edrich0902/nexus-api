<?php

namespace App\Models\Push;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushDevice extends Model
{
    public const PLATFORMS = ['ios', 'android'];

    protected $fillable = [
        'user_id',
        'personal_access_token_id',
        'platform',
        'push_token',
        'device_name',
        'app_version',
        'last_seen_at',
    ];

    protected $hidden = [
        'push_token',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
