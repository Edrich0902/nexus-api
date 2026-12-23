<?php

namespace App\Services\Digest;

use App\Models\Digest\WeeklyDigest;
use App\Models\Spotify\SpotifyTrack;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class WeeklyDigestService
{
    /**
     * Return the user's digest for the given ISO week (Monday-Sunday).
     * Persists a snapshot if missing or when $refresh is true.
     *
     * @return array<string, mixed>
     */
    public function forWeek(User $user, CarbonImmutable $date, bool $refresh = false): array
    {
        $weekStart = $date->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $weekEnd = $weekStart->addDays(6)->endOfDay();
        $weekStartStr = $weekStart->toDateString();

        if (! $refresh) {
            $existing = WeeklyDigest::query()
                ->where('user_id', $user->id)
                ->whereDate('week_start', $weekStartStr)
                ->first();

            if ($existing instanceof WeeklyDigest) {
                return $this->formatDigest($existing);
            }
        }

        $summary = $this->buildSummary($user, $weekStart, $weekEnd);
        $headline = $this->buildHeadline($summary);

        $digest = WeeklyDigest::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'week_start' => $weekStartStr,
            ],
            [
                'week_end' => $weekEnd->toDateString(),
                'headline' => $headline,
                'summary' => $summary,
                'generated_at' => now(),
            ],
        );

        return $this->formatDigest($digest);
    }

    /**
     * Return the latest N weeks (default 4) plus the active digest.
     *
     * @return array{active: array<string, mixed>, weeks: list<array{week_start: string, week_end: string, label: string}>}
     */
    public function index(User $user, int $count = 4): array
    {
        $currentMonday = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();
        $weeks = [];

        for ($i = 0; $i < $count; $i++) {
            $start = $currentMonday->subWeeks($i);
            $end = $start->addDays(6);
            $weeks[] = [
                'week_start' => $start->toDateString(),
                'week_end' => $end->toDateString(),
                'label' => $start->format('M j').'–'.($start->month === $end->month ? $end->format('j') : $end->format('M j')),
            ];
        }

        // Default to the current week; refresh it so live data stays current.
        $active = $this->forWeek($user, $currentMonday, refresh: true);

        return [
            'active' => $active,
            'weeks' => $weeks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDigest(WeeklyDigest $digest): array
    {
        $start = CarbonImmutable::parse($digest->week_start);
        $end = CarbonImmutable::parse($digest->week_end);

        return [
            'week_start' => $start->toDateString(),
            'week_end' => $end->toDateString(),
            'iso_week' => $start->isoWeek(),
            'label' => $start->format('M j').'–'.($start->month === $end->month ? $end->format('j') : $end->format('M j')),
            'headline' => $digest->headline,
            'summary' => $digest->summary,
            'generated_at' => $digest->generated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $listening = $this->listeningSummary($user, $start, $end);
        $sports = $this->sportsSummary($user, $start, $end);
        $f1 = $this->f1Summary($start, $end);
        $cellar = $this->cellarSummary($user, $start, $end);
        $library = $this->librarySummary($user, $start, $end);
        $github = $this->githubSummary($user, $start, $end);

        return [
            'listening' => $listening,
            'sports' => $sports,
            'f1' => $f1,
            'cellar' => $cellar,
            'library' => $library,
            'github' => $github,
            'insights' => $this->buildInsights($user, $start, $end, $listening),
        ];
    }

    /**
     * Deeper cross-module "data within the data" stats for Wrapped & Digest.
     *
     * @param  array<string, mixed>  $listening
     * @return array<string, mixed>
     */
    private function buildInsights(User $user, CarbonImmutable $start, CarbonImmutable $end, array $listening): array
    {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        // Listening binge & streak
        $dayRows = DB::table('spotify_recently_played')
            ->selectRaw('DATE(played_at) as d, COUNT(*) as cnt')
            ->where('user_id', $user->id)
            ->whereBetween('played_at', [$start, $end])
            ->groupByRaw('DATE(played_at)')
            ->orderBy('d')
            ->get();

        $bingeDay = null;
        $longestStreak = 0;
        $curStreak = 0;
        $prevDate = null;
        foreach ($dayRows as $row) {
            $d = (string) $row->d;
            $cnt = (int) $row->cnt;
            if ($bingeDay === null || $cnt > $bingeDay['plays']) {
                $bingeDay = ['date' => $d, 'plays' => $cnt];
            }
            if ($prevDate !== null && CarbonImmutable::parse($prevDate)->addDay()->toDateString() === $d) {
                $curStreak++;
            } else {
                $curStreak = 1;
            }
            $longestStreak = max($longestStreak, $curStreak);
            $prevDate = $d;
        }

        $obsessedRow = DB::table('spotify_recently_played as srp')
            ->join('spotify_tracks as st', 'st.id', '=', 'srp.spotify_track_id')
            ->selectRaw('st.name as track_name, DATE(srp.played_at) as d, COUNT(*) as cnt')
            ->where('srp.user_id', $user->id)
            ->whereBetween('srp.played_at', [$start, $end])
            ->groupByRaw('st.id, st.name, DATE(srp.played_at)')
            ->orderByDesc('cnt')
            ->first();

        // Sports chaos stats
        $sportEvents = DB::table('sports_events')
            ->select(['home_team', 'away_team', 'home_score', 'away_score', 'league_name'])
            ->whereBetween('event_date', [$startDate, $endDate])
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->get();

        $totalPoints = 0;
        $highestScoring = null;
        $closest = null;
        foreach ($sportEvents as $ev) {
            $h = (int) $ev->home_score;
            $a = (int) $ev->away_score;
            $sum = $h + $a;
            $totalPoints += $sum;
            $margin = abs($h - $a);
            if ($highestScoring === null || $sum > $highestScoring['total']) {
                $highestScoring = [
                    'match' => "{$ev->home_team} vs {$ev->away_team}",
                    'score' => "{$h}–{$a}",
                    'total' => $sum,
                    'league' => (string) ($ev->league_name ?? ''),
                ];
            }
            if ($margin > 0 && ($closest === null || $margin < $closest['margin'])) {
                $closest = [
                    'match' => "{$ev->home_team} vs {$ev->away_team}",
                    'score' => "{$h}–{$a}",
                    'margin' => $margin,
                    'league' => (string) ($ev->league_name ?? ''),
                ];
            }
        }

        // F1 telemetry volume
        $f1SessionKeys = DB::table('f1_sessions')
            ->whereBetween('date_start', [$start, $end])
            ->pluck('session_key')
            ->all();
        $f1Laps = $f1SessionKeys !== []
            ? (int) DB::table('f1_laps')->whereIn('session_key', $f1SessionKeys)->count()
            : 0;

        // GitHub snapshot contributions in period
        $ghContribs = 0;
        $busiestCodeDay = null;
        $mergedPrs = 0;
        $openPrs = 0;
        $ghStreak = 0;
        $topLangs = [];
        $snap = DB::table('github_stats_snapshots')->where('user_id', $user->id)->orderByDesc('computed_at')->first();
        if ($snap && is_string($snap->payload)) {
            $payload = json_decode($snap->payload, true);
            if (is_array($payload)) {
                $mergedPrs = (int) ($payload['merged_pr_count'] ?? 0);
                $openPrs = (int) ($payload['open_pr_count'] ?? 0);
                $ghStreak = (int) ($payload['longest_streak'] ?? 0);
                $topLangs = array_slice(is_array($payload['languages'] ?? null) ? $payload['languages'] : [], 0, 4);
                foreach ($payload['calendar']['weeks'] ?? [] as $week) {
                    foreach ($week['contribution_days'] ?? [] as $cd) {
                        $date = (string) ($cd['date'] ?? '');
                        $cnt = (int) ($cd['count'] ?? 0);
                        if ($date >= $startDate && $date <= $endDate) {
                            $ghContribs += $cnt;
                            if ($cnt > 0 && ($busiestCodeDay === null || $cnt > $busiestCodeDay['count'])) {
                                $busiestCodeDay = ['date' => $date, 'count' => $cnt];
                            }
                        }
                    }
                }
            }
        }

        return [
            'listening' => [
                'nonstop_days' => round(((int) ($listening['minutes'] ?? 0)) / 1440, 1),
                'longest_streak_days' => $longestStreak,
                'binge_day' => $bingeDay,
                'most_replayed_in_day' => $obsessedRow ? [
                    'track' => (string) $obsessedRow->track_name,
                    'date' => (string) $obsessedRow->d,
                    'plays' => (int) $obsessedRow->cnt,
                ] : null,
            ],
            'sports' => [
                'total_points' => $totalPoints,
                'highest_scoring' => $highestScoring,
                'closest_match' => $closest,
            ],
            'f1' => [
                'sessions_synced' => count($f1SessionKeys),
                'laps_synced' => $f1Laps,
            ],
            'github' => [
                'contributions' => $ghContribs,
                'busiest_day' => $busiestCodeDay,
                'merged_pr_count' => $mergedPrs,
                'open_pr_count' => $openPrs,
                'longest_streak' => $ghStreak,
                'top_languages' => $topLangs,
            ],
            'life' => [
                'activity_events' => (int) DB::table('activity_events')->where('user_id', $user->id)->whereBetween('occurred_at', [$start, $end])->count(),
                'total_cellar' => (int) DB::table('cellar_wines')->where('user_id', $user->id)->whereNull('deleted_at')->count(),
                'total_books' => (int) DB::table('library_books')->where('user_id', $user->id)->whereNull('deleted_at')->count(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listeningSummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $start->addDays($i);
            $days[$d->toDateString()] = [
                'date' => $d->toDateString(),
                'label' => substr($d->format('D'), 0, 1),
                'day_name' => $d->format('l'),
                'minutes' => 0,
                'plays' => 0,
                'ms' => 0,
            ];
        }

        $tracks = SpotifyTrack::query()
            ->select(['id', 'name', 'duration_ms', 'artists', 'album_image_url'])
            ->whereIn('id', function ($sub) use ($user, $start, $end): void {
                $sub->select('spotify_track_id')
                    ->from('spotify_recently_played')
                    ->where('user_id', $user->id)
                    ->whereBetween('played_at', [$start, $end])
                    ->distinct();
            })
            ->get()
            ->keyBy('id');

        $totalMs = 0;
        $totalPlays = 0;
        $trackCounts = [];
        $artistCounts = [];
        $hourCounts = array_fill(0, 24, 0);
        $nightPlays = 0;

        $query = DB::table('spotify_recently_played')
            ->select(['spotify_track_id', 'played_at'])
            ->where('user_id', $user->id)
            ->whereBetween('played_at', [$start, $end])
            ->orderBy('played_at');

        foreach ($query->cursor() as $row) {
            $track = $tracks->get($row->spotify_track_id);
            if (! $track instanceof SpotifyTrack) {
                continue;
            }
            $ms = max(0, (int) ($track->duration_ms ?? 0));
            $dateKey = substr((string) $row->played_at, 0, 10);
            if (isset($days[$dateKey])) {
                $days[$dateKey]['ms'] += $ms;
                $days[$dateKey]['plays']++;
            }
            $totalMs += $ms;
            $totalPlays++;
            $hour = (int) substr((string) $row->played_at, 11, 2);
            if ($hour >= 0 && $hour < 24) {
                $hourCounts[$hour]++;
                if ($hour >= 22 || $hour < 5) {
                    $nightPlays++;
                }
            }
            $trackCounts[$track->id] = ($trackCounts[$track->id] ?? 0) + 1;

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
                $artistCounts[$key] ??= ['id' => $id, 'name' => $name, 'plays' => 0, 'ms' => 0];
                $artistCounts[$key]['plays']++;
                $artistCounts[$key]['ms'] += $ms;
            }
        }

        $minutes = (int) round($totalMs / 60000);
        $priorStart = $start->subWeek();
        $priorEnd = $start->subSecond();
        $priorMinutes = $this->listeningMinutesForRange($user, $priorStart, $priorEnd);
        $deltaPercent = $priorMinutes > 0
            ? (int) round((($minutes - $priorMinutes) / $priorMinutes) * 100)
            : null;

        $dayList = [];
        $peakDay = null;
        foreach ($days as $bucket) {
            $dayMins = (int) round($bucket['ms'] / 60000);
            $entry = [
                'date' => $bucket['date'],
                'label' => $bucket['label'],
                'day_name' => $bucket['day_name'],
                'minutes' => $dayMins,
                'plays' => $bucket['plays'],
            ];
            $dayList[] = $entry;
            if ($dayMins > 0 && ($peakDay === null || $dayMins > $peakDay['minutes'])) {
                $peakDay = ['day_name' => $entry['day_name'], 'minutes' => $dayMins];
            }
        }

        arsort($trackCounts);
        uasort($artistCounts, fn (array $a, array $b) => $b['plays'] <=> $a['plays']);

        $topTrackId = array_key_first($trackCounts);
        $topTrackModel = $topTrackId !== null ? $tracks->get($topTrackId) : null;
        $topArtistKey = array_key_first($artistCounts);
        $topArtist = $topArtistKey !== null ? $artistCounts[$topArtistKey] : null;

        $topTrackEntries = [];
        foreach (array_slice($trackCounts, 0, 5, true) as $tid => $count) {
            $m = $tracks->get($tid);
            if (! $m instanceof SpotifyTrack) {
                continue;
            }
            $topTrackEntries[] = [
                'name' => $m->name,
                'artist' => collect($m->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                'album_image_url' => $m->album_image_url,
                'plays' => $count,
            ];
        }

        $topArtistSlice = array_slice($artistCounts, 0, 5, true);
        $artistIds = collect($topArtistSlice)->pluck('id')->filter()->values()->all();
        $artistMeta = $artistIds !== []
            ? DB::table('spotify_artists')->whereIn('spotify_id', $artistIds)->get(['spotify_id', 'images', 'genres'])->keyBy('spotify_id')
            : collect();

        $topArtistEntries = [];
        $genreCounts = [];
        foreach ($topArtistSlice as $a) {
            $img = null;
            if ($a['id']) {
                $meta = $artistMeta->get($a['id']);
                if ($meta) {
                    $decoded = is_string($meta->images) ? json_decode($meta->images, true) : $meta->images;
                    if (is_array($decoded) && is_string($decoded[0]['url'] ?? null) && $decoded[0]['url'] !== '') {
                        $img = $decoded[0]['url'];
                    }
                    $genres = is_string($meta->genres) ? json_decode($meta->genres, true) : $meta->genres;
                    if (is_array($genres)) {
                        foreach ($genres as $g) {
                            if (is_string($g) && trim($g) !== '') {
                                $genreCounts[trim($g)] = ($genreCounts[trim($g)] ?? 0) + $a['plays'];
                            }
                        }
                    }
                }
            }
            $topArtistEntries[] = [
                'spotify_id' => $a['id'],
                'name' => $a['name'],
                'image_url' => $img,
                'plays' => $a['plays'],
                'minutes' => (int) round($a['ms'] / 60000),
            ];
        }

        arsort($genreCounts);
        $topGenre = array_key_first($genreCounts);
        $peakHour = 0;
        $peakHourPlays = 0;
        foreach ($hourCounts as $h => $cnt) {
            if ($cnt > $peakHourPlays) {
                $peakHour = $h;
                $peakHourPlays = $cnt;
            }
        }

        $uniqueTracks = count($trackCounts);
        $uniqueArtists = count($artistCounts);
        $repeatRate = $totalPlays > 0 ? (int) round((1 - ($uniqueTracks / $totalPlays)) * 100) : 0;
        $nightShare = $totalPlays > 0 ? (int) round(($nightPlays / $totalPlays) * 100) : 0;
        $loyaltyPct = ($totalPlays > 0 && $topArtist !== null)
            ? min(100, (int) round(($topArtist['plays'] / $totalPlays) * 100))
            : 0;

        $vibeRow = DB::table('spotify_recently_played as srp')
            ->join('track_audio_features as taf', 'taf.spotify_track_id', '=', 'srp.spotify_track_id')
            ->where('srp.user_id', $user->id)
            ->whereBetween('srp.played_at', [$start, $end])
            ->whereNotNull('taf.energy')
            ->selectRaw('AVG(taf.energy) as energy, AVG(taf.valence) as valence, AVG(taf.danceability) as danceability, AVG(taf.acousticness) as acousticness, AVG(taf.tempo) as tempo')
            ->first();

        $vibe = ($vibeRow && $vibeRow->energy !== null) ? [
            'energy' => round((float) $vibeRow->energy, 2),
            'valence' => round((float) $vibeRow->valence, 2),
            'danceability' => round((float) $vibeRow->danceability, 2),
            'acousticness' => round((float) $vibeRow->acousticness, 2),
            'tempo' => $vibeRow->tempo !== null ? (int) round((float) $vibeRow->tempo) : null,
        ] : null;

        $archetype = $this->resolveArchetype($nightShare, $loyaltyPct, $repeatRate, $vibe['energy'] ?? null, $totalPlays);

        return [
            'minutes' => $minutes,
            'plays' => $totalPlays,
            'prior_minutes' => $priorMinutes,
            'delta_percent' => $deltaPercent,
            'peak_day' => $peakDay,
            'peak_hour' => $peakHourPlays > 0 ? $peakHour : null,
            'hours' => $hourCounts,
            'unique_tracks' => $uniqueTracks,
            'unique_artists' => $uniqueArtists,
            'repeat_rate' => $repeatRate,
            'night_share' => $nightShare,
            'loyalty_percent' => $loyaltyPct,
            'top_genre' => $topGenre ? ucwords($topGenre) : null,
            'vibe' => $vibe,
            'archetype' => $archetype,
            'days' => $dayList,
            'top_track' => $topTrackModel ? [
                'name' => $topTrackModel->name,
                'artist' => collect($topTrackModel->artists ?? [])->pluck('name')->filter()->implode(', ') ?: 'Unknown artist',
                'album_image_url' => $topTrackModel->album_image_url,
                'plays' => $trackCounts[$topTrackId],
            ] : null,
            'top_artist' => $topArtist ? [
                'name' => $topArtist['name'],
                'image_url' => $topArtistEntries[0]['image_url'] ?? null,
                'plays' => $topArtist['plays'],
                'minutes' => (int) round($topArtist['ms'] / 60000),
            ] : null,
            'top_tracks' => $topTrackEntries,
            'top_artists' => $topArtistEntries,
        ];
    }

    /**
     * @return array{name: string, tagline: string}
     */
    private function resolveArchetype(int $nightShare, int $loyaltyPct, int $repeatRate, ?float $energy, int $plays): array
    {
        if ($plays === 0) {
            return ['name' => 'The Quiet Observer', 'tagline' => 'Taking a breather from the speakers.'];
        }
        if ($nightShare >= 35) {
            return ['name' => 'The Midnight Explorer', 'tagline' => 'Your best tracks come alive after dark.'];
        }
        if ($loyaltyPct >= 28 || $repeatRate >= 55) {
            return ['name' => 'The Loyal Devotee', 'tagline' => 'When a song hits, you run it back.'];
        }
        if ($energy !== null && $energy >= 0.72) {
            return ['name' => 'The High-Voltage Sprinter', 'tagline' => 'All gas, no brakes on the aux.'];
        }
        if ($energy !== null && $energy <= 0.48) {
            return ['name' => 'The Velvet Drifter', 'tagline' => 'Warm tempos and late-afternoon grooves.'];
        }

        return ['name' => 'The Eclectic Curator', 'tagline' => 'Balanced tastes across genres and moods.'];
    }

    private function listeningMinutesForRange(User $user, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $ms = DB::table('spotify_recently_played')
            ->join('spotify_tracks', 'spotify_tracks.id', '=', 'spotify_recently_played.spotify_track_id')
            ->where('spotify_recently_played.user_id', $user->id)
            ->whereBetween('spotify_recently_played.played_at', [$start, $end])
            ->sum('spotify_tracks.duration_ms');

        return (int) round(((int) $ms) / 60000);
    }

    /**
     * @return array<string, mixed>
     */
    private function sportsSummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $favTeams = DB::table('sports_favorites')
            ->where('user_id', $user->id)
            ->where('kind', 'team')
            ->pluck('name')
            ->map(fn ($n) => strtolower(trim((string) $n)))
            ->filter()
            ->all();

        $events = DB::table('sports_events')
            ->select(['id', 'sport_slug', 'league_name', 'home_team', 'away_team', 'home_badge_url', 'away_badge_url', 'league_badge_url', 'home_score', 'away_score', 'event_date', 'status'])
            ->whereBetween('event_date', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->orderByDesc('event_date')
            ->get();

        $mapped = $events->map(function ($e) use ($favTeams): array {
            $home = strtolower(trim((string) $e->home_team));
            $away = strtolower(trim((string) $e->away_team));
            $starred = in_array($home, $favTeams, true) || in_array($away, $favTeams, true);

            return [
                'id' => (int) $e->id,
                'sport_slug' => (string) $e->sport_slug,
                'league_name' => (string) ($e->league_name ?? ''),
                'home_team' => (string) $e->home_team,
                'away_team' => (string) $e->away_team,
                'home_badge_url' => $e->home_badge_url ? (string) $e->home_badge_url : null,
                'away_badge_url' => $e->away_badge_url ? (string) $e->away_badge_url : null,
                'league_badge_url' => $e->league_badge_url ? (string) $e->league_badge_url : null,
                'home_score' => (int) $e->home_score,
                'away_score' => (int) $e->away_score,
                'event_date' => (string) $e->event_date,
                'starred' => $starred,
            ];
        })->sortByDesc(fn (array $e) => [$e['starred'] ? 1 : 0, $e['event_date']])
            ->values();

        return [
            'count' => $mapped->count(),
            'starred_count' => $mapped->where('starred', true)->count(),
            'highlights' => $mapped->take(6)->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function f1Summary(CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $meeting = DB::table('f1_meetings')
            ->select(['meeting_key', 'meeting_name', 'circuit_short_name', 'country_name', 'date_start', 'date_end'])
            ->where('is_cancelled', false)
            ->whereBetween('date_start', [$start, $end])
            ->orderBy('date_start')
            ->first();

        if (! $meeting) {
            return null;
        }

        $sessionsCount = DB::table('f1_sessions')
            ->where('meeting_key', $meeting->meeting_key)
            ->where('is_cancelled', false)
            ->count();

        $replayReady = DB::table('f1_sessions')
            ->where('meeting_key', $meeting->meeting_key)
            ->whereNotNull('replay_synced_at')
            ->exists();

        return [
            'meeting_name' => (string) $meeting->meeting_name,
            'circuit_short_name' => (string) ($meeting->circuit_short_name ?? ''),
            'country_name' => (string) ($meeting->country_name ?? ''),
            'sessions_count' => $sessionsCount,
            'replay_ready' => $replayReady,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cellarSummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $items = [];

        $tastings = DB::table('cellar_wine_tastings')
            ->join('cellar_wines', 'cellar_wines.id', '=', 'cellar_wine_tastings.cellar_wine_id')
            ->where('cellar_wine_tastings.user_id', $user->id)
            ->whereBetween('cellar_wine_tastings.tasted_on', [$startDate, $endDate])
            ->select(['cellar_wines.name', 'cellar_wines.vintage', 'cellar_wines.media_url', 'cellar_wine_tastings.rating', 'cellar_wine_tastings.occasion'])
            ->orderByDesc('cellar_wine_tastings.tasted_on')
            ->limit(10)
            ->get();

        foreach ($tastings as $t) {
            $title = trim($t->name.($t->vintage ? ' '.$t->vintage : ''));
            $items[] = [
                'tag' => 'Wine',
                'name' => $title,
                'note' => $t->occasion ?: ($t->rating ? "Rated {$t->rating}/5" : 'Logged tasting'),
                'image_url' => $t->media_url ? (string) $t->media_url : null,
            ];
        }

        $beers = DB::table('beer_beers')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$start, $end])
            ->select(['name', 'abv', 'rating', 'media_url'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        foreach ($beers as $b) {
            $items[] = [
                'tag' => 'Beer',
                'name' => (string) $b->name,
                'note' => $b->abv ? "{$b->abv}% ABV" : 'Added to log',
                'image_url' => $b->media_url ? (string) $b->media_url : null,
            ];
        }

        $spirits = DB::table('spirit_spirits')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereBetween('created_at', [$start, $end])
            ->select(['name', 'category', 'media_url'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        foreach ($spirits as $s) {
            $items[] = [
                'tag' => 'Spirit',
                'name' => (string) $s->name,
                'note' => $s->category ? (string) $s->category : 'Added to shelf',
                'image_url' => $s->media_url ? (string) $s->media_url : null,
            ];
        }

        $meals = DB::table('kitchen_recipes')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereBetween('last_cooked_on', [$startDate, $endDate])
            ->select(['id', 'source', 'notes'])
            ->orderByDesc('last_cooked_on')
            ->limit(5)
            ->get();

        return [
            'tastings_count' => $tastings->count() + $beers->count() + $spirits->count(),
            'meals_count' => $meals->count(),
            'items' => array_slice($items, 0, 8),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function librarySummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        $books = DB::table('library_books')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($startDate, $endDate): void {
                $q->whereBetween('finished_at', [$startDate, $endDate])
                    ->orWhereBetween('started_at', [$startDate, $endDate]);
            })
            ->select(['title', 'authors', 'status', 'rating', 'finished_at', 'media_url'])
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get();

        return [
            'count' => $books->count(),
            'items' => $books->map(fn ($b) => [
                'title' => (string) $b->title,
                'status' => $b->finished_at !== null && $b->finished_at >= $startDate && $b->finished_at <= $endDate
                    ? 'Finished'
                    : ucfirst(str_replace('_', ' ', (string) ($b->status ?? 'reading'))),
                'rating' => $b->rating !== null ? (int) $b->rating : null,
                'image_url' => $b->media_url ? (string) $b->media_url : null,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function githubSummary(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $repos = DB::table('github_repos')
            ->where('user_id', $user->id)
            ->whereBetween('pushed_at', [$start, $end])
            ->select(['full_name', 'language', 'pushed_at'])
            ->orderByDesc('pushed_at')
            ->limit(10)
            ->get();

        return [
            'active_repos' => $repos->count(),
            'repos' => $repos->take(5)->map(fn ($r) => [
                'full_name' => (string) $r->full_name,
                'language' => $r->language ? (string) $r->language : null,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function buildHeadline(array $summary): string
    {
        $mins = (int) ($summary['listening']['minutes'] ?? 0);
        $tastings = (int) ($summary['cellar']['tastings_count'] ?? 0);
        $books = (int) ($summary['library']['count'] ?? 0);
        $sports = (int) ($summary['sports']['count'] ?? 0);

        if ($mins === 0 && $tastings === 0 && $books === 0 && $sports === 0) {
            return 'A quiet week across Nexus.';
        }

        if ($mins >= 600 && $sports > 0) {
            return 'Heavy rotation and a packed sports slate.';
        }

        if ($tastings >= 2) {
            return 'A good week for the cellar and the speakers.';
        }

        if ($books > 0) {
            return 'Good reading, steady listening.';
        }

        return 'Your week in review.';
    }
}
