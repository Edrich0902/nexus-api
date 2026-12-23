<?php

namespace App\Jobs\Sports;

use App\Jobs\Sports\Concerns\RunsLightSportsSync;
use App\Services\Sports\EspnLiveSyncService;
use App\Services\Sports\SportsSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SyncFootballStandingsJob implements ShouldQueue
{
    use Queueable;
    use RunsLightSportsSync;

    public int $timeout = 45;

    public function __construct()
    {
        $this->onQueue((string) config('services.sportsdb.sync.queue', 'default'));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('sports-sync-standings'))
                ->expireAfter($this->timeout + 10)
                ->releaseAfter(30),
        ];
    }

    public function handle(SportsSyncService $sync, EspnLiveSyncService $espnSync): void
    {
        $ok = $this->runOrReleaseOnRateLimit(
            fn () => $sync->syncStandings(),
        );

        try {
            $espnSync->syncRugbyStandings();
        } catch (\Throwable) {
            // Best-effort ESPN rugby standings; never fail football standings sync.
        }

        if ($ok) {
            RebuildSportsHomeSnapshotJob::dispatch();
        }
    }
}
