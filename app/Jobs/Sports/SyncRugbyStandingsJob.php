<?php

namespace App\Jobs\Sports;

use App\Services\Sports\EspnLiveSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class SyncRugbyStandingsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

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
            (new WithoutOverlapping('sports-sync-rugby-standings'))
                ->dontRelease()
                ->expireAfter($this->timeout + 30),
        ];
    }

    public function handle(EspnLiveSyncService $espnSync): void
    {
        $espnSync->syncRugbyStandings();
    }
}
