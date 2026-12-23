<?php

namespace App\Console\Commands\Sports;

use App\Services\Sports\EspnLiveSyncService;
use Illuminate\Console\Command;

class SportsSyncLiveCommand extends Command
{
    protected $signature = 'sports:sync-live';

    protected $description = 'Poll ESPN keyless scoreboards for currently live fixtures and update scores.';

    public function handle(EspnLiveSyncService $service): int
    {
        $result = $service->syncLive();

        $this->info(sprintf(
            'Active events: %d | Leagues polled: %d | Updated: %d',
            $result['active_events'],
            $result['leagues_polled'],
            $result['updated'],
        ));

        return self::SUCCESS;
    }
}
