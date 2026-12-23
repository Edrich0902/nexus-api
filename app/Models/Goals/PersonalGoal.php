<?php

namespace App\Models\Goals;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonalGoal extends Model
{
    public const METRICS = [
        'books_finished',
        'wines_tasted',
        'beers_logged',
        'spirits_logged',
        'recipes_cooked',
        'listening_hours',
        'active_repos',
    ];

    protected $fillable = [
        'user_id',
        'title',
        'metric',
        'period',
        'target',
        'year',
        'month',
        'is_active',
    ];

    protected $casts = [
        'target' => 'integer',
        'year' => 'integer',
        'month' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
