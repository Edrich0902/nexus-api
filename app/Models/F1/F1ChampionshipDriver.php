<?php

namespace App\Models\F1;

use Illuminate\Database\Eloquent\Model;

class F1ChampionshipDriver extends Model
{
    protected $table = 'f1_championship_drivers';

    protected $fillable = [
        'meeting_key',
        'session_key',
        'year',
        'driver_number',
        'position_current',
        'position_start',
        'points_current',
        'points_start',
    ];

    protected function casts(): array
    {
        return [
            'meeting_key' => 'integer',
            'session_key' => 'integer',
            'year' => 'integer',
            'driver_number' => 'integer',
            'position_current' => 'integer',
            'position_start' => 'integer',
            'points_current' => 'float',
            'points_start' => 'float',
        ];
    }

    /**
     * OpenF1 session_keys are not chronological — prefer the snapshot tied to
     * the most recently finished session, not max(session_key).
     */
    public static function latestSessionKeyForYear(int $year): ?int
    {
        $key = static::query()
            ->where('f1_championship_drivers.year', $year)
            ->join('f1_sessions', 'f1_sessions.session_key', '=', 'f1_championship_drivers.session_key')
            ->orderByDesc('f1_sessions.date_end')
            ->orderByDesc('f1_sessions.date_start')
            ->orderByDesc('f1_championship_drivers.session_key')
            ->value('f1_championship_drivers.session_key');

        return $key !== null ? (int) $key : null;
    }
}
