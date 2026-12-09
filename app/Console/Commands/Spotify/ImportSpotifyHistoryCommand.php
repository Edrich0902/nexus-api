<?php

namespace App\Console\Commands\Spotify;

use App\Models\Spotify\SpotifyRecentlyPlayed;
use App\Models\Spotify\SpotifyTrack;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportSpotifyHistoryCommand extends Command
{
    protected $signature = 'spotify:import-history
        {path : Path to the Spotify Extended Streaming History directory}
        {--user= : User ID to import plays for (defaults to first user)}
        {--min-ms=30000 : Minimum ms_played to count as a play}
        {--dry-run : Parse and report counts without writing to the database}';

    protected $description = 'One-off backfill of Spotify Extended Streaming History JSON files into spotify_tracks and spotify_recently_played.';

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('path'), '/');
        if (! is_dir($dir)) {
            $this->error("Directory not found: {$dir}");

            return self::FAILURE;
        }

        $userId = $this->resolveUserId();
        if ($userId === null) {
            $this->error('No user found. Pass --user=<id>.');

            return self::FAILURE;
        }

        $files = glob("{$dir}/Streaming_History_Audio_*.json") ?: [];
        sort($files);

        if ($files === []) {
            $this->error("No Streaming_History_Audio_*.json files found in {$dir}");

            return self::FAILURE;
        }

        $minMs = max(0, (int) $this->option('min-ms'));
        $dryRun = (bool) $this->option('dry-run');

        $this->info(sprintf(
            'Found %d audio history file(s) for user #%d (min-ms=%d%s).',
            count($files),
            $userId,
            $minMs,
            $dryRun ? ', DRY RUN' : '',
        ));

        $totalRows = 0;
        $skippedNonTrack = 0;
        $skippedShort = 0;
        $insertedPlays = 0;
        $now = now()->format('Y-m-d H:i:s');

        foreach ($files as $file) {
            $raw = file_get_contents($file);
            $entries = $raw !== false ? json_decode($raw, true) : null;
            if (! is_array($entries)) {
                $this->warn("Skipping unreadable JSON: {$file}");
                continue;
            }

            $valid = [];
            foreach ($entries as $entry) {
                $totalRows++;
                $uri = $entry['spotify_track_uri'] ?? null;
                if (! is_string($uri) || ! str_starts_with($uri, 'spotify:track:')) {
                    $skippedNonTrack++;
                    continue;
                }

                $msPlayed = (int) ($entry['ms_played'] ?? 0);
                if ($msPlayed < $minMs) {
                    $skippedShort++;
                    continue;
                }

                $ts = $entry['ts'] ?? null;
                if (! is_string($ts) || $ts === '') {
                    continue;
                }

                $spotifyId = substr($uri, strlen('spotify:track:'));
                $valid[] = [
                    'spotify_id' => $spotifyId,
                    'uri' => $uri,
                    'name' => (string) ($entry['master_metadata_track_name'] ?? 'Unknown Track'),
                    'artist' => (string) ($entry['master_metadata_album_artist_name'] ?? 'Unknown Artist'),
                    'album_name' => $entry['master_metadata_album_album_name'] ?? null,
                    'ms_played' => $msPlayed,
                    'played_at' => CarbonImmutable::parse($ts)->utc()->format('Y-m-d H:i:s'),
                ];
            }

            if ($dryRun || $valid === []) {
                $insertedPlays += count($valid);
                $this->line(sprintf('  %s: %d valid plays', basename($file), count($valid)));
                continue;
            }

            foreach (array_chunk($valid, 500) as $chunk) {
                $trackRows = [];
                $spotifyIds = [];
                foreach ($chunk as $row) {
                    $sid = $row['spotify_id'];
                    $spotifyIds[$sid] = true;
                    if (! isset($trackRows[$sid])) {
                        $trackRows[$sid] = [
                            'spotify_id' => $sid,
                            'name' => mb_substr($row['name'], 0, 255),
                            'duration_ms' => $row['ms_played'],
                            'explicit' => false,
                            'album_name' => $row['album_name'] !== null ? mb_substr((string) $row['album_name'], 0, 255) : null,
                            'artists' => json_encode([['name' => $row['artist']]], JSON_THROW_ON_ERROR),
                            'uri' => $row['uri'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                SpotifyTrack::insertOrIgnore(array_values($trackRows));

                $idMap = SpotifyTrack::query()
                    ->whereIn('spotify_id', array_keys($spotifyIds))
                    ->pluck('id', 'spotify_id');

                $playRows = [];
                foreach ($chunk as $row) {
                    $trackId = $idMap[$row['spotify_id']] ?? null;
                    if ($trackId === null) {
                        continue;
                    }
                    $playRows[] = [
                        'user_id' => $userId,
                        'spotify_track_id' => $trackId,
                        'played_at' => $row['played_at'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $insertedPlays += DB::table('spotify_recently_played')->insertOrIgnore($playRows);
            }

            $this->line(sprintf('  %s: processed %d plays', basename($file), count($valid)));
        }

        $this->newLine();
        $this->info(sprintf(
            'Done. Total entries: %d | Non-track skipped: %d | Short (<%dms) skipped: %d | %s: %d',
            $totalRows,
            $skippedNonTrack,
            $minMs,
            $skippedShort,
            $dryRun ? 'Eligible plays' : 'Inserted plays',
            $insertedPlays,
        ));

        return self::SUCCESS;
    }

    private function resolveUserId(): ?int
    {
        $opt = $this->option('user');
        if ($opt !== null && $opt !== '') {
            return User::query()->whereKey((int) $opt)->value('id');
        }

        return User::query()->orderBy('id')->value('id');
    }
}
