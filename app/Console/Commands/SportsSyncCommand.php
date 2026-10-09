<?php

namespace App\Console\Commands;

use App\Services\Sports\SportsSyncDispatcher;
use Illuminate\Console\Command;

class SportsSyncCommand extends Command
{
    protected $signature = 'sports:sync {--type=all : all|fixtures|day|standings|leagues|home}';

    protected $description = 'Dispatch SportsDB sync jobs';

    public function handle(SportsSyncDispatcher $dispatcher): int
    {
        $type = (string) $this->option('type');

        if (! in_array($type, SportsSyncDispatcher::TYPES, true)) {
            $this->error('Invalid type. Use: '.implode(', ', SportsSyncDispatcher::TYPES));

            return self::FAILURE;
        }

        $dispatcher->dispatch($type);

        $this->info("Dispatched sports {$type} sync.");

        return self::SUCCESS;
    }
}
