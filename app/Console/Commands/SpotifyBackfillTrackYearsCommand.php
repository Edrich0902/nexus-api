<?php

namespace App\Console\Commands;

use App\Integrations\Spotify\SpotifyIntegration;
use App\Models\Integration\IntegrationConnection;
use App\Models\Spotify\SpotifyTrack;
use App\Services\Spotify\SpotifyCatalogService;
use Illuminate\Console\Command;

class SpotifyBackfillTrackYearsCommand extends Command
{
    protected $signature = 'spotify:backfill-years {--limit=0 : Max tracks to process (0 = all)}';

    protected $description = 'Backfill album release_year on existing spotify_tracks rows via Spotify API';

    public function handle(SpotifyIntegration $spotify, SpotifyCatalogService $catalog): int
    {
        $connection = IntegrationConnection::query()
            ->where('provider', SpotifyIntegration::PROVIDER)
            ->where('status', IntegrationConnection::STATUS_ACTIVE)
            ->first();

        if ($connection === null) {
            $this->error('No active Spotify connection found.');

            return self::FAILURE;
        }

        $limit = max(0, (int) $this->option('limit'));
        $query = SpotifyTrack::query()
            ->whereNull('release_year')
            ->orderBy('id');

        $total = $query->count();
        if ($total === 0) {
            $this->info('All tracks already have release_year populated.');

            return self::SUCCESS;
        }

        $target = $limit > 0 ? min($limit, $total) : $total;
        $this->info("Backfilling release_year for {$target} tracks...");

        $processed = 0;
        $updated = 0;

        $query->chunkById(50, function ($tracks) use ($spotify, $catalog, $connection, $target, &$processed, &$updated): bool {
            $ids = $tracks->pluck('spotify_id')->filter()->values()->all();
            if ($ids === []) {
                return true;
            }

            $response = $spotify->get($connection, '/tracks', [
                'ids' => implode(',', $ids),
            ]);

            foreach ($response->json('tracks') ?? [] as $trackPayload) {
                if (! is_array($trackPayload)) {
                    continue;
                }
                $saved = $catalog->upsertTrack($trackPayload);
                if ($saved?->release_year !== null) {
                    $updated++;
                }
            }

            $processed += count($ids);
            if ($processed >= $target) {
                return false;
            }

            return true;
        });

        $this->info("Done. Processed {$processed} tracks, updated {$updated} release years.");

        return self::SUCCESS;
    }
}
