<?php

namespace App\Services\Spotify;

use App\Models\Spotify\SpotifyTrack;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SpotifyHistoryService
{
    /**
     * Plays on today's MM-DD across all years in the user's history.
     *
     * @return array{month: int, day: int, years: list<array<string, mixed>>}
     */
    public function onThisDay(User $user, ?int $month = null, ?int $day = null): array
    {
        $now = now();
        $month ??= (int) $now->month;
        $day ??= (int) $now->day;

        $rows = DB::table('spotify_recently_played')
            ->select(['spotify_track_id', 'played_at'])
            ->where('user_id', $user->id)
            ->whereMonth('played_at', $month)
            ->whereDay('played_at', $day)
            ->orderByDesc('played_at')
            ->get();

        if ($rows->isEmpty()) {
            return ['month' => $month, 'day' => $day, 'years' => []];
        }

        $trackIds = $rows->pluck('spotify_track_id')->unique()->values()->all();
        $tracks = SpotifyTrack::query()->whereIn('id', $trackIds)->get()->keyBy('id');

        $byYear = [];
        foreach ($rows as $row) {
            $year = (int) substr((string) $row->played_at, 0, 4);
            $track = $tracks->get($row->spotify_track_id);
            if (! $track instanceof SpotifyTrack) {
                continue;
            }
            $durationMs = max(0, (int) ($track->duration_ms ?? 0));
            $byYear[$year] ??= ['year' => $year, 'plays' => 0, 'ms' => 0, 'tracks' => []];
            $byYear[$year]['plays']++;
            $byYear[$year]['ms'] += $durationMs;
            $tid = $track->id;
            $byYear[$year]['tracks'][$tid] ??= [
                'id' => $track->id,
                'name' => $track->name,
                'artist' => collect($track->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                'album_image_url' => $track->album_image_url,
                'uri' => $track->uri,
                'plays' => 0,
            ];
            $byYear[$year]['tracks'][$tid]['plays']++;
        }

        krsort($byYear);
        $years = [];
        foreach ($byYear as $bucket) {
            $topTracks = array_values($bucket['tracks']);
            usort($topTracks, fn (array $a, array $b) => $b['plays'] <=> $a['plays']);
            $years[] = [
                'year' => $bucket['year'],
                'plays' => $bucket['plays'],
                'minutes' => (int) round($bucket['ms'] / 60000),
                'tracks' => array_slice($topTracks, 0, 5),
            ];
        }

        return ['month' => $month, 'day' => $day, 'years' => $years];
    }

    /**
     * Year-by-year listening summary using a memory-safe cursor scan.
     *
     * @return array{years: list<array<string, mixed>>}
     */
    public function yearlyRecap(User $user): array
    {
        $tracks = SpotifyTrack::query()
            ->select(['id', 'name', 'duration_ms', 'artists', 'album_image_url'])
            ->whereIn('id', function ($sub) use ($user): void {
                $sub->select('spotify_track_id')
                    ->from('spotify_recently_played')
                    ->where('user_id', $user->id)
                    ->distinct();
            })
            ->get()
            ->keyBy('id');

        if ($tracks->isEmpty()) {
            return ['years' => []];
        }

        $query = DB::table('spotify_recently_played')
            ->select(['spotify_track_id', 'played_at'])
            ->where('user_id', $user->id)
            ->orderBy('played_at');

        $byYear = [];
        foreach ($query->cursor() as $row) {
            $year = (int) substr((string) $row->played_at, 0, 4);
            $track = $tracks->get($row->spotify_track_id);
            if (! $track instanceof SpotifyTrack) {
                continue;
            }
            $durationMs = max(0, (int) ($track->duration_ms ?? 0));
            $byYear[$year] ??= [
                'year' => $year,
                'plays' => 0,
                'ms' => 0,
                'tracks' => [],
                'artists' => [],
            ];
            $byYear[$year]['plays']++;
            $byYear[$year]['ms'] += $durationMs;
            $byYear[$year]['tracks'][$track->id] = ($byYear[$year]['tracks'][$track->id] ?? 0) + 1;

            foreach ($track->artists ?? [] as $artist) {
                if (! is_array($artist)) {
                    continue;
                }
                $name = is_string($artist['name'] ?? null) ? trim($artist['name']) : '';
                if ($name === '') {
                    continue;
                }
                $id = is_string($artist['id'] ?? null) && $artist['id'] !== '' ? $artist['id'] : null;
                $key = $id ?? 'name:'.strtolower($name);
                $byYear[$year]['artists'][$key] ??= ['name' => $name, 'plays' => 0];
                $byYear[$year]['artists'][$key]['plays']++;
            }
        }

        krsort($byYear);
        $years = [];
        foreach ($byYear as $bucket) {
            arsort($bucket['tracks']);
            uasort($bucket['artists'], fn (array $a, array $b) => $b['plays'] <=> $a['plays']);

            $topTrackId = array_key_first($bucket['tracks']);
            $topTrackModel = $topTrackId !== null ? $tracks->get($topTrackId) : null;
            $topArtistKey = array_key_first($bucket['artists']);
            $topArtist = $topArtistKey !== null ? $bucket['artists'][$topArtistKey] : null;

            $years[] = [
                'year' => $bucket['year'],
                'plays' => $bucket['plays'],
                'minutes' => (int) round($bucket['ms'] / 60000),
                'unique_tracks' => count($bucket['tracks']),
                'unique_artists' => count($bucket['artists']),
                'top_track' => $topTrackModel ? [
                    'name' => $topTrackModel->name,
                    'artist' => collect($topTrackModel->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                    'plays' => $bucket['tracks'][$topTrackId],
                ] : null,
                'top_artist' => $topArtist !== null ? [
                    'name' => $topArtist['name'],
                    'plays' => $topArtist['plays'],
                ] : null,
            ];
        }

        return ['years' => $years];
    }
}
