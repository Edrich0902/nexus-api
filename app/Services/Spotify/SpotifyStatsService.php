<?php

namespace App\Services\Spotify;

use App\Integrations\Spotify\SpotifyIntegration;
use App\Models\Spotify\SpotifyArtist;
use App\Models\Spotify\SpotifyListenSample;
use App\Models\Spotify\SpotifyRecentlyPlayed;
use App\Models\Spotify\SpotifyTopItem;
use App\Models\Spotify\SpotifyTrack;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SpotifyStatsService
{
    public const VALID_RANGES = ['7d', '30d', '6m', 'year', 'all'];

    public function __construct(
        private readonly ListeningProfileService $listeningProfile,
        private readonly SpotifyIntegration $spotify,
        private readonly SpotifyCatalogService $catalog,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user, string $range = '30d'): array
    {
        $range = in_array($range, self::VALID_RANGES, true) ? $range : '30d';
        [$since, $spotifyRange, $audioDays] = $this->rangeBounds($range);

        $tracksById = SpotifyTrack::query()->get()->keyBy('id');

        $playsQuery = DB::table('spotify_recently_played')
            ->select(['spotify_track_id', 'played_at', 'context_type'])
            ->where('user_id', $user->id)
            ->orderBy('played_at');

        if ($since !== null) {
            $playsQuery->where('played_at', '>=', $since);
        }

        $playCount = 0;

        $totalMs = 0;
        $explicitCount = 0;
        $releaseYearSum = 0;
        $releaseYearCount = 0;
        $oldestTrack = null;

        $uniqueTrackIds = [];
        $uniqueArtistKeys = [];
        $activeDaysMap = [];
        $decadesMap = [];
        $hoursMap = array_fill(0, 24, ['plays' => 0, 'ms' => 0]);
        $weekdaysMap = [
            'Mon' => ['plays' => 0, 'ms' => 0],
            'Tue' => ['plays' => 0, 'ms' => 0],
            'Wed' => ['plays' => 0, 'ms' => 0],
            'Thu' => ['plays' => 0, 'ms' => 0],
            'Fri' => ['plays' => 0, 'ms' => 0],
            'Sat' => ['plays' => 0, 'ms' => 0],
            'Sun' => ['plays' => 0, 'ms' => 0],
        ];
        $daypartsMap = [
            'morning' => 0,
            'afternoon' => 0,
            'evening' => 0,
            'night' => 0,
        ];
        $contextsMap = [];
        $trackAgg = [];
        $artistAgg = [];
        $albumAgg = [];
        $dailyMap = [];
        $periodMap = [];
        $dailyTrackMap = [];
        $firstPlay = null;

        foreach ($playsQuery->cursor() as $row) {
            $playCount++;
            $track = $tracksById->get($row->spotify_track_id);
            if (! $track instanceof SpotifyTrack) {
                continue;
            }
            $playedAt = $row->played_at !== null ? Carbon::parse($row->played_at) : null;
            $play = (object) [
                'played_at' => $playedAt,
                'context_type' => $row->context_type,
            ];

            $durationMs = max(0, (int) ($track->duration_ms ?? 0));
            $totalMs += $durationMs;

            if ($track->explicit) {
                $explicitCount++;
            }

            $uniqueTrackIds[$track->id] = true;

            if ($track->release_year !== null) {
                $year = (int) $track->release_year;
                $releaseYearSum += $year;
                $releaseYearCount++;

                if ($oldestTrack === null || $year < $oldestTrack['release_year']) {
                    $artistLabel = collect($track->artists ?? [])
                        ->pluck('name')
                        ->filter()
                        ->implode(', ');
                    $oldestTrack = [
                        'name' => $track->name,
                        'artist' => $artistLabel !== '' ? $artistLabel : 'Unknown artist',
                        'release_year' => $year,
                    ];
                }

                $decade = (int) (floor($year / 10) * 10);
                $decadesMap[$decade] ??= ['decade' => $decade, 'label' => "{$decade}s", 'plays' => 0, 'ms' => 0];
                $decadesMap[$decade]['plays']++;
                $decadesMap[$decade]['ms'] += $durationMs;
            }

            if ($play->played_at !== null) {
                $dateKey = $play->played_at->toDateString();
                $activeDaysMap[$dateKey] = true;
                $dailyMap[$dateKey] ??= ['date' => $dateKey, 'plays' => 0, 'ms' => 0];
                $dailyMap[$dateKey]['plays']++;
                $dailyMap[$dateKey]['ms'] += $durationMs;

                $dayTrackKey = $dateKey.'|'.$track->id;
                $dailyTrackMap[$dayTrackKey] ??= [
                    'date' => $dateKey,
                    'track_name' => $track->name,
                    'artist' => collect($track->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                    'plays' => 0,
                ];
                $dailyTrackMap[$dayTrackKey]['plays']++;

                if ($firstPlay === null) {
                    $firstPlay = [
                        'date' => $dateKey,
                        'track_name' => $track->name,
                        'artist' => collect($track->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                    ];
                }

                $periodKey = match ($range) {
                    '7d', '30d' => $dateKey,
                    default => $play->played_at->format('Y-m'),
                };
                $periodLabel = match ($range) {
                    '7d', '30d' => $play->played_at->format('M j'),
                    default => $play->played_at->format('M Y'),
                };
                $periodMap[$periodKey] ??= ['period' => $periodKey, 'label' => $periodLabel, 'total' => 0, 'ms' => 0, 'artists' => []];
                $periodMap[$periodKey]['total']++;
                $periodMap[$periodKey]['ms'] += $durationMs;

                $hour = (int) $play->played_at->format('G');
                $hoursMap[$hour]['plays']++;
                $hoursMap[$hour]['ms'] += $durationMs;

                $day = $play->played_at->format('D');
                if (isset($weekdaysMap[$day])) {
                    $weekdaysMap[$day]['plays']++;
                    $weekdaysMap[$day]['ms'] += $durationMs;
                }

                $bucket = match (true) {
                    $hour >= 5 && $hour < 12 => 'morning',
                    $hour >= 12 && $hour < 17 => 'afternoon',
                    $hour >= 17 && $hour < 22 => 'evening',
                    default => 'night',
                };
                $daypartsMap[$bucket]++;
            }

            $ctx = $this->normaliseContext($play->context_type);
            $contextsMap[$ctx] ??= ['type' => $ctx, 'label' => ucfirst($ctx), 'plays' => 0];
            $contextsMap[$ctx]['plays']++;

            if (! isset($trackAgg[$track->id])) {
                $trackAgg[$track->id] = ['track' => $track, 'plays' => 0, 'ms' => 0];
            }
            $trackAgg[$track->id]['plays']++;
            $trackAgg[$track->id]['ms'] += $durationMs;

            if (is_string($track->album_name) && $track->album_name !== '') {
                $albumKey = strtolower($track->album_name);
                if (! isset($albumAgg[$albumKey])) {
                    $albumAgg[$albumKey] = [
                        'name' => $track->album_name,
                        'artist' => collect($track->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                        'image_url' => $track->album_image_url,
                        'plays' => 0,
                        'ms' => 0,
                    ];
                }
                $albumAgg[$albumKey]['plays']++;
                $albumAgg[$albumKey]['ms'] += $durationMs;
            }

            foreach ($track->artists ?? [] as $artist) {
                if (! is_array($artist)) {
                    continue;
                }
                $artistId = is_string($artist['id'] ?? null) && $artist['id'] !== '' ? $artist['id'] : null;
                $artistName = is_string($artist['name'] ?? null) ? $artist['name'] : '';
                $key = $artistId ?? strtolower($artistName);
                if ($key === '') {
                    continue;
                }
                $uniqueArtistKeys[$key] = true;
                if (! isset($artistAgg[$key])) {
                    $artistAgg[$key] = [
                        'id' => $artistId ?? $key,
                        'spotify_id' => $artistId,
                        'sample_track_spotify_id' => $track->spotify_id,
                        'name' => $artistName !== '' ? $artistName : 'Unknown artist',
                        'plays' => 0,
                        'ms' => 0,
                    ];
                }
                $artistAgg[$key]['plays']++;
                $artistAgg[$key]['ms'] += $durationMs;

                if (isset($periodKey)) {
                    $periodMap[$periodKey]['artists'][$key] ??= [
                        'id' => $artistId ?? $key,
                        'spotify_id' => $artistId,
                        'name' => $artistName !== '' ? $artistName : 'Unknown artist',
                        'plays' => 0,
                    ];
                    $periodMap[$periodKey]['artists'][$key]['plays']++;
                }
            }
        }

        // $playCount already tracked in cursor loop
        $activeDays = count($activeDaysMap);
        $minutesPlayed = (int) round($totalMs / 60000);
        $hoursPlayed = round($totalMs / 3600000, 1);
        $dailyAvgMinutes = $activeDays > 0 ? round($minutesPlayed / $activeDays, 1) : 0.0;

        [$currentStreak, $longestStreak] = $this->computeStreaks(array_keys($activeDaysMap));
        $discoveryRate = $this->computeDiscoveryRate($user, $since, array_keys($uniqueTrackIds));
        [$trackedMinutes, $completionRate] = $this->computeListenSamples($user, $since);

        $decades = collect($decadesMap)
            ->sortByDesc('plays')
            ->map(fn (array $row) => [
                'decade' => $row['decade'],
                'label' => $row['label'],
                'plays' => $row['plays'],
                'minutes' => (int) round($row['ms'] / 60000),
                'share' => $releaseYearCount > 0 ? round($row['plays'] / $releaseYearCount, 4) : 0.0,
            ])
            ->values()
            ->all();

        $hours = [];
        $peakHour = null;
        $peakHourPlays = 0;
        foreach ($hoursMap as $hour => $row) {
            if ($row['plays'] > $peakHourPlays) {
                $peakHourPlays = $row['plays'];
                $peakHour = $hour;
            }
            $hours[] = [
                'hour' => $hour,
                'plays' => $row['plays'],
                'minutes' => (int) round($row['ms'] / 60000),
            ];
        }

        $weekdays = [];
        foreach ($weekdaysMap as $day => $row) {
            $weekdays[] = [
                'day' => $day,
                'plays' => $row['plays'],
                'minutes' => (int) round($row['ms'] / 60000),
            ];
        }

        $daypartsSorted = $daypartsMap;
        arsort($daypartsSorted);
        $peakBucket = $playCount > 0 ? array_key_first($daypartsSorted) : null;
        $peakBucketShare = ($playCount > 0 && $peakBucket !== null)
            ? round($daypartsMap[$peakBucket] / $playCount, 4)
            : 0.0;
        $dayparts = [];
        foreach ($daypartsMap as $bucket => $count) {
            $dayparts[] = [
                'bucket' => $bucket,
                'count' => $count,
                'share' => $playCount > 0 ? round($count / $playCount, 4) : 0.0,
            ];
        }

        $contexts = collect($contextsMap)
            ->sortByDesc('plays')
            ->map(fn (array $row) => [
                'type' => $row['type'],
                'label' => $row['label'],
                'plays' => $row['plays'],
                'share' => $playCount > 0 ? round($row['plays'] / $playCount, 4) : 0.0,
            ])
            ->values()
            ->all();

        [$topArtists, $genresFromPlayed] = $this->buildTopArtists($user, $artistAgg, $spotifyRange);
        $topTracks = $this->buildTopTracks($user, $trackAgg, $spotifyRange);
        $topAlbums = $this->buildTopAlbums($albumAgg);
        $onRepeat = $this->buildOnRepeat($trackAgg);
        $genres = $genresFromPlayed !== [] ? $genresFromPlayed : $this->fallbackGenres($user, $spotifyRange);
        $heatmap = $this->buildHeatmap($user);
        $timeline = $this->buildTimeline($periodMap);
        $loyalty = $this->buildLoyalty($artistAgg, $playCount);
        $milestones = $this->buildMilestones($user, $dailyMap, $dailyTrackMap, $firstPlay);

        return [
            'range' => $range,
            'spotify_range' => $spotifyRange,
            'since' => $since?->toIso8601String(),
            'summary' => [
                'plays' => $playCount,
                'minutes_played' => $minutesPlayed,
                'hours_played' => $hoursPlayed,
                'daily_avg_minutes' => $dailyAvgMinutes,
                'unique_tracks' => count($uniqueTrackIds),
                'unique_artists' => count($uniqueArtistKeys),
                'active_days' => $activeDays,
                'current_streak_days' => $currentStreak,
                'longest_streak_days' => $longestStreak,
                'discovery_rate' => $discoveryRate,
                'explicit_pct' => $playCount > 0 ? round($explicitCount / $playCount, 4) : 0.0,
                'avg_release_year' => $releaseYearCount > 0 ? (int) round($releaseYearSum / $releaseYearCount) : null,
                'oldest_track' => $oldestTrack,
                'tracked_listen_minutes' => $trackedMinutes,
                'completion_rate' => $completionRate,
                'top_genre' => $genres[0]['genre'] ?? null,
                'peak_bucket' => $peakBucket,
                'peak_hour' => $peakHour,
            ],
            'decades' => $decades,
            'clock' => [
                'hours' => $hours,
                'peak_hour' => $peakHour,
                'weekdays' => $weekdays,
                'dayparts' => $dayparts,
                'peak_bucket' => $peakBucket,
                'peak_bucket_share' => $peakBucketShare,
            ],
            'contexts' => $contexts,
            'top_artists' => $topArtists,
            'top_tracks' => $topTracks,
            'top_albums' => $topAlbums,
            'on_repeat' => $onRepeat,
            'genres' => $genres,
            'heatmap' => $heatmap,
            'timeline' => $timeline,
            'loyalty' => $loyalty,
            'milestones' => $milestones,
            'audio' => $this->listeningProfile->windowForDays($user, $audioDays),
            'computed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{0: Carbon|null, 1: string, 2: int|null}
     */
    private function rangeBounds(string $range): array
    {
        return match ($range) {
            '7d' => [Carbon::now()->subDays(7), 'short_term', 7],
            '30d' => [Carbon::now()->subDays(30), 'short_term', 30],
            '6m' => [Carbon::now()->subMonths(6), 'medium_term', 183],
            'year' => [Carbon::now()->startOfYear(), 'long_term', Carbon::now()->dayOfYear],
            default => [null, 'long_term', null],
        };
    }

    private function normaliseContext(?string $contextType): string
    {
        return match ($contextType) {
            'playlist', 'album', 'artist', 'collection' => $contextType,
            default => 'other',
        };
    }

    /**
     * @param  list<string>  $dates
     * @return array{0: int, 1: int}
     */
    private function computeStreaks(array $dates): array
    {
        if ($dates === []) {
            return [0, 0];
        }

        sort($dates);
        $longest = 1;
        $run = 1;

        for ($i = 1, $len = count($dates); $i < $len; $i++) {
            $prev = Carbon::parse($dates[$i - 1]);
            $curr = Carbon::parse($dates[$i]);
            if ($prev->diffInDays($curr) === 1) {
                $run++;
                $longest = max($longest, $run);
            } else {
                $run = 1;
            }
        }

        $today = Carbon::today()->toDateString();
        $yesterday = Carbon::yesterday()->toDateString();
        $last = $dates[count($dates) - 1];
        $current = ($last === $today || $last === $yesterday) ? $run : 0;

        return [$current, $longest];
    }

    /**
     * @param  list<int>  $uniqueTrackIds
     */
    private function computeDiscoveryRate(User $user, ?Carbon $since, array $uniqueTrackIds): ?float
    {
        if ($uniqueTrackIds === []) {
            return null;
        }

        if ($since === null) {
            return null;
        }

        $previouslyHeard = SpotifyRecentlyPlayed::query()
            ->where('user_id', $user->id)
            ->where('played_at', '<', $since)
            ->whereIn('spotify_track_id', $uniqueTrackIds)
            ->distinct()
            ->count('spotify_track_id');

        $newTracks = max(0, count($uniqueTrackIds) - $previouslyHeard);

        return round($newTracks / count($uniqueTrackIds), 4);
    }

    /**
     * @return array{0: int, 1: float|null}
     */
    private function computeListenSamples(User $user, ?Carbon $since): array
    {
        $query = SpotifyListenSample::query()->where('user_id', $user->id);
        if ($since !== null) {
            $query->where('played_at', '>=', $since);
        }

        $samples = $query->get(['listened_ms', 'weight']);
        if ($samples->isEmpty()) {
            return [0, null];
        }

        $totalMs = 0;
        $completed = 0;
        foreach ($samples as $sample) {
            $totalMs += max(0, (int) $sample->listened_ms);
            if ((float) $sample->weight >= 0.8) {
                $completed++;
            }
        }

        return [
            (int) round($totalMs / 60000),
            round($completed / $samples->count(), 4),
        ];
    }

    /**
     * @param  array<string, array{id: string, spotify_id: string|null, name: string, plays: int, ms: int}>  $artistAgg
     * @return array{0: list<array<string, mixed>>, 1: list<array{genre: string, count: int}>}
     */
    private function buildTopArtists(User $user, array $artistAgg, string $spotifyRange): array
    {
        if ($artistAgg !== []) {
            $unresolvedTrackIds = collect($artistAgg)
                ->sortByDesc(fn (array $row) => [$row['ms'], $row['plays']])
                ->take(10)
                ->filter(fn (array $row) => $row['spotify_id'] === null && is_string($row['sample_track_spotify_id'] ?? null))
                ->pluck('sample_track_spotify_id')
                ->unique()
                ->values()
                ->all();

            if ($unresolvedTrackIds !== []) {
                $resolvedArtists = $this->hydrateTrackArtists($user, $unresolvedTrackIds);
                $merged = [];
                foreach ($artistAgg as $row) {
                    if ($row['spotify_id'] === null && is_string($row['sample_track_spotify_id'] ?? null)) {
                        $foundId = $resolvedArtists[$row['sample_track_spotify_id']][strtolower($row['name'])] ?? null;
                        if ($foundId !== null) {
                            $row['spotify_id'] = $foundId;
                            $row['id'] = $foundId;
                        }
                    }
                    $canonKey = $row['spotify_id'] ?? strtolower($row['name']);
                    if (! isset($merged[$canonKey])) {
                        $merged[$canonKey] = $row;
                    } else {
                        $merged[$canonKey]['plays'] += $row['plays'];
                        $merged[$canonKey]['ms'] += $row['ms'];
                    }
                }
                $artistAgg = $merged;
            }

            $spotifyIds = collect($artistAgg)
                ->pluck('spotify_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $dbArtists = SpotifyArtist::query()
                ->whereIn('spotify_id', $spotifyIds)
                ->get()
                ->keyBy('spotify_id');

            $topSlice = collect($artistAgg)
                ->sortByDesc(fn (array $row) => [$row['ms'], $row['plays']])
                ->take(10)
                ->values();

            $missingIds = $topSlice
                ->pluck('spotify_id')
                ->filter(fn (?string $id) => $id !== null && ($dbArtists->get($id)?->images ?? []) === [])
                ->unique()
                ->values()
                ->all();

            if ($missingIds !== []) {
                $this->hydrateMissingArtists($user, $missingIds, $dbArtists);
            }

            $genreCounts = [];
            foreach ($artistAgg as $row) {
                $artist = $row['spotify_id'] ? $dbArtists->get($row['spotify_id']) : null;
                foreach ($artist?->genres ?? [] as $genre) {
                    if (! is_string($genre) || $genre === '') {
                        continue;
                    }
                    $genreCounts[$genre] = ($genreCounts[$genre] ?? 0) + $row['plays'];
                }
            }
            arsort($genreCounts);
            $genres = [];
            foreach (array_slice($genreCounts, 0, 15, true) as $genre => $count) {
                $genres[] = ['genre' => $genre, 'count' => $count];
            }

            $top = $topSlice
                ->map(function (array $row, int $idx) use ($dbArtists): array {
                    $db = $row['spotify_id'] ? $dbArtists->get($row['spotify_id']) : null;

                    return [
                        'rank' => $idx + 1,
                        'plays' => $row['plays'],
                        'minutes' => (int) round($row['ms'] / 60000),
                        'artist' => [
                            'id' => $db?->spotify_id ?? $row['id'],
                            'name' => $db?->name ?? $row['name'],
                            'genres' => $db?->genres ?? [],
                            'images' => $db?->images ?? [],
                            'external_url' => $db?->external_url,
                        ],
                    ];
                })
                ->all();

            return [$top, $genres];
        }

        $fallback = SpotifyTopItem::query()
            ->with('artist')
            ->where('user_id', $user->id)
            ->where('type', 'artist')
            ->where('time_range', $spotifyRange)
            ->orderBy('rank')
            ->limit(10)
            ->get()
            ->filter(fn (SpotifyTopItem $row) => $row->artist !== null)
            ->map(fn (SpotifyTopItem $row) => [
                'rank' => (int) $row->rank,
                'plays' => null,
                'minutes' => null,
                'artist' => [
                    'id' => $row->artist->spotify_id,
                    'name' => $row->artist->name,
                    'genres' => $row->artist->genres ?? [],
                    'images' => $row->artist->images ?? [],
                    'external_url' => $row->artist->external_url,
                ],
            ])
            ->values()
            ->all();

        return [$fallback, []];
    }

    /**
     * @param  array<int, array{track: SpotifyTrack, plays: int, ms: int}>  $trackAgg
     * @return list<array<string, mixed>>
     */
    private function buildTopTracks(User $user, array $trackAgg, string $spotifyRange): array
    {
        if ($trackAgg !== []) {
            return collect($trackAgg)
                ->sortByDesc(fn (array $row) => [$row['plays'], $row['ms']])
                ->take(10)
                ->values()
                ->map(fn (array $row, int $idx) => [
                    'rank' => $idx + 1,
                    'plays' => $row['plays'],
                    'minutes' => (int) round($row['ms'] / 60000),
                    'track' => $this->trackArray($row['track']),
                ])
                ->all();
        }

        return SpotifyTopItem::query()
            ->with('track')
            ->where('user_id', $user->id)
            ->where('type', 'track')
            ->where('time_range', $spotifyRange)
            ->orderBy('rank')
            ->limit(10)
            ->get()
            ->filter(fn (SpotifyTopItem $row) => $row->track !== null)
            ->map(fn (SpotifyTopItem $row) => [
                'rank' => (int) $row->rank,
                'plays' => null,
                'minutes' => null,
                'track' => $this->trackArray($row->track),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{track: SpotifyTrack, plays: int, ms: int}>  $trackAgg
     * @return list<array<string, mixed>>
     */
    private function buildOnRepeat(array $trackAgg): array
    {
        return collect($trackAgg)
            ->filter(fn (array $row) => $row['plays'] >= 2)
            ->sortByDesc(fn (array $row) => [$row['plays'], $row['ms']])
            ->take(8)
            ->values()
            ->map(fn (array $row) => [
                'play_count' => $row['plays'],
                'minutes' => (int) round($row['ms'] / 60000),
                'track' => $this->trackArray($row['track']),
            ])
            ->all();
    }

    /**
     * @return list<array{genre: string, count: int}>
     */
    private function fallbackGenres(User $user, string $spotifyRange): array
    {
        $items = SpotifyTopItem::query()
            ->with('artist')
            ->where('user_id', $user->id)
            ->where('type', 'artist')
            ->where('time_range', $spotifyRange)
            ->get();

        $counts = [];
        foreach ($items as $item) {
            foreach ($item->artist?->genres ?? [] as $genre) {
                if (is_string($genre) && $genre !== '') {
                    $counts[$genre] = ($counts[$genre] ?? 0) + 1;
                }
            }
        }
        arsort($counts);

        $out = [];
        foreach (array_slice($counts, 0, 15, true) as $genre => $count) {
            $out[] = ['genre' => $genre, 'count' => $count];
        }

        return $out;
    }

    /**
     * @param  list<string>  $spotifyIds
     * @param  Collection<string, SpotifyArtist>  $dbArtists
     */
    private function hydrateMissingArtists(User $user, array $spotifyIds, Collection $dbArtists): void
    {
        try {
            $connection = $this->spotify->connectionFor($user);
            if ($connection === null || ! $connection->isActive()) {
                return;
            }

            $response = $this->spotify->get($connection, '/artists', [
                'ids' => implode(',', array_slice($spotifyIds, 0, 50)),
            ]);

            foreach ($response->json('artists') ?? [] as $payload) {
                if (! is_array($payload)) {
                    continue;
                }
                $artist = $this->catalog->upsertArtist($payload);
                if ($artist !== null) {
                    $dbArtists->put($artist->spotify_id, $artist);
                }
            }
        } catch (\Throwable) {
            // Best-effort hydration; never fail stats if Spotify rate-limits.
        }
    }

    /**
     * @param  list<string>  $trackSpotifyIds
     * @return array<string, array<string, string>> track_spotify_id => [lowercase artist name => spotify artist id]
     */
    private function hydrateTrackArtists(User $user, array $trackSpotifyIds): array
    {
        $resolved = [];
        try {
            $connection = $this->spotify->connectionFor($user);
            if ($connection === null || ! $connection->isActive()) {
                return $resolved;
            }

            $response = $this->spotify->get($connection, '/tracks', [
                'ids' => implode(',', array_slice($trackSpotifyIds, 0, 50)),
            ]);

            foreach ($response->json('tracks') ?? [] as $payload) {
                if (! is_array($payload)) {
                    continue;
                }
                $track = $this->catalog->upsertTrack($payload);
                if ($track === null) {
                    continue;
                }
                foreach ($track->artists ?? [] as $artist) {
                    $id = $artist['id'] ?? null;
                    $name = $artist['name'] ?? null;
                    if (is_string($id) && $id !== '' && is_string($name) && $name !== '') {
                        $resolved[$track->spotify_id][strtolower($name)] = $id;
                    }
                }
            }
        } catch (\Throwable) {
            // Best-effort hydration; never fail stats if Spotify rate-limits.
        }

        return $resolved;
    }

    /**
     * @param  array<string, array{name: string, artist: string, image_url: string|null, plays: int, ms: int}>  $albumAgg
     * @return list<array<string, mixed>>
     */
    private function buildTopAlbums(array $albumAgg): array
    {
        return collect($albumAgg)
            ->sortByDesc(fn (array $row) => [$row['plays'], $row['ms']])
            ->take(10)
            ->values()
            ->map(fn (array $row, int $idx) => [
                'rank' => $idx + 1,
                'name' => $row['name'],
                'artist' => $row['artist'],
                'image_url' => $row['image_url'],
                'plays' => $row['plays'],
                'minutes' => (int) round($row['ms'] / 60000),
            ])
            ->all();
    }

    /**
     * @return list<array{date: string, plays: int, minutes: int}>
     */
    private function buildHeatmap(User $user): array
    {
        $since = Carbon::now()->subDays(364)->startOfDay();
        $rows = SpotifyRecentlyPlayed::query()
            ->with('track:id,duration_ms')
            ->where('user_id', $user->id)
            ->where('played_at', '>=', $since)
            ->get(['spotify_track_id', 'played_at']);

        $byDay = [];
        foreach ($rows as $row) {
            if ($row->played_at === null) {
                continue;
            }
            $date = $row->played_at->toDateString();
            $byDay[$date] ??= ['date' => $date, 'plays' => 0, 'ms' => 0];
            $byDay[$date]['plays']++;
            $byDay[$date]['ms'] += max(0, (int) ($row->track?->duration_ms ?? 0));
        }

        ksort($byDay);

        return array_values(array_map(fn (array $d) => [
            'date' => $d['date'],
            'plays' => $d['plays'],
            'minutes' => (int) round($d['ms'] / 60000),
        ], $byDay));
    }

    /**
     * @param  array<string, array{period: string, label: string, total: int, ms: int, artists: array<string, array{id: string, spotify_id: string|null, name: string, plays: int}>}>  $periodMap
     * @return list<array<string, mixed>>
     */
    private function buildTimeline(array $periodMap): array
    {
        ksort($periodMap);
        $slice = array_slice($periodMap, -12, 12, true);

        $artistIds = [];
        foreach ($slice as $p) {
            foreach ($p['artists'] as $a) {
                if ($a['spotify_id'] !== null) {
                    $artistIds[] = $a['spotify_id'];
                }
            }
        }
        $dbArtists = $artistIds !== []
            ? SpotifyArtist::query()->whereIn('spotify_id', array_unique($artistIds))->get()->keyBy('spotify_id')
            : collect();

        $out = [];
        foreach ($slice as $p) {
            if ($p['artists'] === []) {
                continue;
            }
            $artists = $p['artists'];
            uasort($artists, fn (array $a, array $b) => $b['plays'] <=> $a['plays']);
            $top = reset($artists);
            $db = $top['spotify_id'] ? $dbArtists->get($top['spotify_id']) : null;
            $images = $db?->images ?? [];

            $out[] = [
                'period' => $p['period'],
                'label' => $p['label'],
                'top_artist' => $db?->name ?? $top['name'],
                'top_artist_id' => $db?->spotify_id ?? $top['id'],
                'top_artist_image' => is_array($images) && isset($images[0]['url']) ? $images[0]['url'] : null,
                'artist_plays' => $top['plays'],
                'total_plays' => $p['total'],
                'minutes' => (int) round($p['ms'] / 60000),
                'share' => $p['total'] > 0 ? round($top['plays'] / $p['total'], 4) : 0.0,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array{id: string, spotify_id: string|null, name: string, plays: int, ms: int}>  $artistAgg
     * @return array{top5_share: float|null, top1_artist: string|null, top1_share: float|null, total_artists: int}
     */
    private function buildLoyalty(array $artistAgg, int $playCount): array
    {
        if ($artistAgg === [] || $playCount <= 0) {
            return [
                'top5_share' => null,
                'top1_artist' => null,
                'top1_share' => null,
                'total_artists' => 0,
            ];
        }

        $sorted = array_values($artistAgg);
        usort($sorted, fn (array $a, array $b) => $b['plays'] <=> $a['plays']);

        $top5Plays = array_sum(array_map(fn (array $a) => $a['plays'], array_slice($sorted, 0, 5)));
        $top1 = $sorted[0];

        return [
            'top5_share' => round(min(1.0, $top5Plays / $playCount), 4),
            'top1_artist' => $top1['name'],
            'top1_share' => round(min(1.0, $top1['plays'] / $playCount), 4),
            'total_artists' => count($sorted),
        ];
    }

    /**
     * @param  array<string, array{date: string, plays: int, ms: int}>  $dailyMap
     * @param  array<string, array{date: string, track_name: string, artist: string, plays: int}>  $dailyTrackMap
     * @param  array{date: string, track_name: string, artist: string}|null  $firstPlay
     * @return array<string, mixed>
     */
    private function buildMilestones(User $user, array $dailyMap, array $dailyTrackMap, ?array $firstPlay): array
    {
        $peakDay = null;
        foreach ($dailyMap as $day) {
            if ($peakDay === null || $day['plays'] > $peakDay['plays']) {
                $peakDay = $day;
            }
        }

        $obsessedDay = null;
        foreach ($dailyTrackMap as $entry) {
            if ($obsessedDay === null || $entry['plays'] > $obsessedDay['plays']) {
                $obsessedDay = $entry;
            }
        }

        return [
            'all_time_plays' => SpotifyRecentlyPlayed::query()->where('user_id', $user->id)->count(),
            'peak_day' => $peakDay !== null ? [
                'date' => $peakDay['date'],
                'plays' => $peakDay['plays'],
                'minutes' => (int) round($peakDay['ms'] / 60000),
            ] : null,
            'obsessed_day' => $obsessedDay !== null && $obsessedDay['plays'] >= 2 ? $obsessedDay : null,
            'first_play' => $firstPlay,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function trackArray(SpotifyTrack $track): array
    {
        return [
            'id' => $track->spotify_id,
            'name' => $track->name,
            'duration_ms' => $track->duration_ms,
            'explicit' => (bool) $track->explicit,
            'album_name' => $track->album_name,
            'album_image_url' => $track->album_image_url,
            'release_year' => $track->release_year,
            'artists' => $track->artists ?? [],
            'external_url' => $track->external_url,
            'uri' => $track->uri,
        ];
    }
}
