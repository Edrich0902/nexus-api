<?php

namespace App\Services\Sports;

use App\Jobs\Sports\RebuildSportsHomeSnapshotJob;
use App\Jobs\Sports\SyncFootballStandingsJob;
use App\Jobs\Sports\SyncRugbyStandingsJob;
use App\Jobs\Sports\SyncSportsDayJob;
use App\Jobs\Sports\SyncSportsFixturesJob;
use App\Jobs\Sports\SyncSportsLeaguesJob;
use App\Models\Sports\SportsSyncRun;

class SportsSyncDispatcher
{
    public const TYPES = ['all', 'fixtures', 'day', 'standings', 'leagues', 'home'];

    /** League metadata barely changes, and a refresh spends a whole minute of the upstream budget. */
    private const LEAGUES_FRESH_HOURS = 24;

    public function dispatch(string $type): void
    {
        match ($type) {
            'leagues' => SyncSportsLeaguesJob::dispatch(),
            'fixtures' => SyncSportsFixturesJob::dispatch(),
            'day' => SyncSportsDayJob::dispatch(),
            'standings' => $this->dispatchStandings(),
            'home' => RebuildSportsHomeSnapshotJob::dispatch(),
            default => $this->dispatchAll(),
        };
    }

    private function dispatchAll(): void
    {
        if (! $this->leaguesAreFresh()) {
            SyncSportsLeaguesJob::dispatch();
        }
        SyncSportsFixturesJob::dispatch();
        SyncSportsDayJob::dispatch();
        SyncFootballStandingsJob::dispatch();
        SyncRugbyStandingsJob::dispatch();
    }

    private function dispatchStandings(): void
    {
        SyncFootballStandingsJob::dispatch();
        SyncRugbyStandingsJob::dispatch();
    }

    private function leaguesAreFresh(): bool
    {
        return SportsSyncRun::query()
            ->where('job', 'leagues')
            ->where('status', SportsSyncRun::STATUS_OK)
            ->where('finished_at', '>=', now()->subHours(self::LEAGUES_FRESH_HOURS))
            ->exists();
    }
}
