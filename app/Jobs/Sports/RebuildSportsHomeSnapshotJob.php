<?php

namespace App\Jobs\Sports;

use App\Services\Sports\SportsHomeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class RebuildSportsHomeSnapshotJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $timeout = 20;

    public function __construct()
    {
        $this->onQueue((string) config('services.sportsdb.sync.queue', 'default'));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        // Release (don't drop) when another rebuild is running — fixtures/day/
        // standings each dispatch one, and the last wave must win so Home/More
        // don't keep a mid-sync snapshot.
        return [
            (new WithoutOverlapping('sports-home-rebuild'))
                ->releaseAfter(15)
                ->expireAfter(120),
        ];
    }

    public function handle(SportsHomeService $home): void
    {
        $home->rebuild();
    }
}
