<?php

namespace App\Services\Sports;

use App\Integrations\SportsDb\SportsDbIntegration;
use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use App\Models\Sports\SportsStanding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SportsHubService
{
    public function __construct(
        private readonly MatchdayService $matchday,
        private readonly SportsDbIntegration $sportsDb,
        private readonly SportsExternalStatsService $externalStats,
    ) {}

    /**
     * Unified Event Center payload (pre-match, live, finished, match & tournament modes).
     *
     * @return array<string, mixed>
     */
    public function eventDetail(int $id): array
    {
        $event = SportsEvent::query()->with('league')->findOrFail($id);
        $hasTeams = $this->hasTeams($event);
        $mode = $hasTeams ? 'match' : 'tournament';

        $stats = $this->safeStats($event);
        $h2h = $hasTeams ? $this->headToHead($event) : [];
        $h2hSummary = $hasTeams ? $this->headToHeadSummary($h2h, (string) $event->home_team) : null;
        $form = $hasTeams ? [
            'home' => $this->teamForm($event->home_team ?? '', $event->id),
            'away' => $this->teamForm($event->away_team ?? '', $event->id),
        ] : ['home' => [], 'away' => []];
        $splits = $hasTeams ? [
            'home' => $this->teamSplits((string) $event->home_team, $event->id, $event->sport_slug),
            'away' => $this->teamSplits((string) $event->away_team, $event->id, $event->sport_slug),
        ] : ['home' => null, 'away' => null];

        $leaderboard = $event->sport_slug === 'golf'
            ? $this->externalStats->golfLeaderboard($event)
            : [];

        $sets = $event->sport_slug === 'tennis'
            ? $this->externalStats->tennisSets($event)
            : [];

        return [
            'event' => $this->serializeEvent($event),
            'mode' => $mode,
            'live' => $stats,
            'h2h' => $h2h,
            'h2h_summary' => $h2hSummary,
            'form' => $form,
            'splits' => $splits,
            'standings' => $stats['table'] ?? $this->leagueTableSnippet($event),
            'leaderboard' => $leaderboard,
            'sets' => $sets,
        ];
    }

    /**
     * Full League Hub payload (profile, standings, upcoming fixtures, recent results).
     *
     * @return array<string, mixed>
     */
    public function leagueDetail(int $id): array
    {
        $league = SportsLeague::query()->findOrFail($id);
        $meta = is_array($league->meta) ? $league->meta : [];

        $latestStanding = SportsStanding::query()
            ->where('sports_league_id', $league->id)
            ->orderByDesc('synced_at')
            ->first();

        $standingRows = is_array($latestStanding?->rows) ? $latestStanding->rows : [];
        $season = $latestStanding?->season;
        if (count($standingRows) <= 5) {
            $espnPath = $this->externalStats->espnPathForLeague($league);
            if ($espnPath !== null) {
                $espn = $this->externalStats->leagueStandings($espnPath);
                if ($espn['rows'] !== []) {
                    $standingRows = $this->externalStats->mergeStandings($espn['rows'], $standingRows);
                    $season = $espn['season'] ?? $season;
                }
            }
        }

        $liveMatches = SportsEvent::query()
            ->where('sports_league_id', $league->id)
            ->where('is_live', true)
            ->get();

        $rows = $this->normalizeStandingRows($standingRows, $liveMatches);

        $upcoming = SportsEvent::query()
            ->with('league')
            ->where('sports_league_id', $league->id)
            ->where('is_live', false)
            ->where('starts_at', '>=', now()->subMinutes(10))
            ->orderBy('starts_at')
            ->limit(16)
            ->get()
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $results = SportsEvent::query()
            ->with('league')
            ->where('sports_league_id', $league->id)
            ->where('is_live', false)
            ->where(function ($q): void {
                $q->whereNotNull('home_score')
                    ->orWhereNotNull('result_text')
                    ->orWhere('starts_at', '<', now()->subHours(2));
            })
            ->orderByDesc('starts_at')
            ->limit(16)
            ->get()
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        return [
            'league' => [
                'id' => $league->id,
                'sportsdb_id' => $league->sportsdb_id,
                'sport_slug' => $league->sport_slug,
                'name' => $league->name,
                'badge_url' => $league->badge_url,
                'country' => $meta['country'] ?? null,
                'season' => $season ?? ($meta['current_season'] ?? null),
                'description' => $meta['description'] ?? null,
            ],
            'standings' => $rows,
            'upcoming' => $upcoming,
            'results' => $results,
        ];
    }

    /**
     * Team / Player Hub payload (merges local DB schedule/form/standings with cached SportsDB profile & roster).
     *
     * @return array<string, mixed>
     */
    public function teamDetail(string $slug, ?string $sportHint = null): array
    {
        $decoded = trim(urldecode($slug));
        $isNumeric = ctype_digit($decoded);

        $localEvents = $isNumeric
            ? collect()
            : SportsEvent::query()
                ->with('league')
                ->when($sportHint !== null, fn ($q) => $q->where('sport_slug', strtolower($sportHint)))
                ->where(function ($q) use ($decoded): void {
                    $q->where('home_team', $decoded)
                        ->orWhere('away_team', $decoded);
                })
                ->orderByDesc('starts_at')
                ->limit(40)
                ->get();

        $profile = $this->resolveProfile($decoded, $isNumeric, $localEvents, $sportHint);
        $canonicalName = (string) ($profile['name'] ?? $decoded);

        if ($localEvents->isEmpty() && $canonicalName !== '') {
            $localEvents = SportsEvent::query()
                ->with('league')
                ->when($sportHint !== null, fn ($q) => $q->where('sport_slug', strtolower($sportHint)))
                ->where(function ($q) use ($canonicalName): void {
                    $q->where('home_team', $canonicalName)
                        ->orWhere('away_team', $canonicalName);
                })
                ->orderByDesc('starts_at')
                ->limit(40)
                ->get();
        }

        $now = now();
        $upcoming = $localEvents
            ->filter(fn (SportsEvent $e): bool => ! $e->is_live && $e->starts_at !== null && $e->starts_at->gte($now->copy()->subMinutes(10)))
            ->sortBy('starts_at')
            ->take(12)
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $results = $localEvents
            ->filter(fn (SportsEvent $e): bool => ! $e->is_live && ($e->home_score !== null || ($e->starts_at !== null && $e->starts_at->lt($now->copy()->subHours(2)))))
            ->sortByDesc('starts_at')
            ->take(12)
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $form = $this->teamForm($canonicalName);
        $splits = $this->teamSplits($canonicalName, null, is_string($profile['sport_slug'] ?? null) ? $profile['sport_slug'] : null);
        $standings = $this->teamStandings($canonicalName);

        $roster = [];
        $news = [];
        $espnPath = null;
        if (($profile['kind'] ?? 'team') === 'team') {
            $teamDbId = $profile['sportsdb_team_id'] ?? null;
            $sportsDbRoster = is_int($teamDbId) && $teamDbId > 0
                ? $this->fetchCachedRoster($teamDbId)
                : [];
            $espnPath = $this->resolveTeamEspnPath($profile, $localEvents);
            $roster = $espnPath !== null && $canonicalName !== ''
                ? $this->externalStats->augmentedRoster($espnPath, $canonicalName, $sportsDbRoster)
                : $sportsDbRoster;
            if ($espnPath !== null) {
                $news = $this->externalStats->news($espnPath, 6);
            }

            // Augment team fixtures & results from ESPN schedule (and SportsDB fallback) when local DB is sparse.
            if ($espnPath !== null && $canonicalName !== '') {
                $extSchedule = $this->externalStats->teamSchedule(
                    $espnPath,
                    $canonicalName,
                    (string) ($profile['sport_slug'] ?? ''),
                    is_string($profile['league_name'] ?? null) ? $profile['league_name'] : null,
                );
                $upcoming = $this->mergeScheduleLists($upcoming, $extSchedule['upcoming'], ascending: true);
                $results = $this->mergeScheduleLists($results, $extSchedule['results'], ascending: false);
            }
            if (($upcoming === [] || $results === []) && is_int($teamDbId) && $teamDbId > 0) {
                $sdbSched = $this->fetchCachedSportsDbSchedule($teamDbId, (string) ($profile['sport_slug'] ?? ''));
                $upcoming = $this->mergeScheduleLists($upcoming, $sdbSched['upcoming'], ascending: true);
                $results = $this->mergeScheduleLists($results, $sdbSched['results'], ascending: false);
            }
            if ($results !== [] && ($splits === null || count($results) > ($splits['played'] ?? 0))) {
                $splits = $this->computeSplitsFromArray($results, $canonicalName);
            }
        }

        $playerStats = [];
        $espnId = $profile['espn_id'] ?? null;
        if (($profile['kind'] ?? 'team') === 'player' && is_string($espnId) && $espnId !== '') {
            $playerStats = $this->externalStats->athleteStats((string) ($profile['sport_slug'] ?? 'soccer'), $espnId);
        }

        return [
            'profile' => $profile,
            'standings' => $standings,
            'form' => $form,
            'season_splits' => $splits,
            'news' => $news,
            'upcoming' => $upcoming,
            'results' => $results,
            'roster' => $roster,
            'player_stats' => $playerStats,
        ];
    }

    /**
     * Merged Following feed across all of the user's favorited teams & competitions.
     *
     * @return array{live: list<array<string, mixed>>, upcoming: list<array<string, mixed>>, recent: list<array<string, mixed>>}
     */
    public function followingFeed(int $userId): array
    {
        $favorites = \App\Models\Sports\SportsFavorite::query()
            ->where('user_id', $userId)
            ->get();

        if ($favorites->isEmpty()) {
            return ['live' => [], 'upcoming' => [], 'recent' => [], 'news' => []];
        }

        $teamNames = $favorites->where('kind', 'team')->pluck('name')->map(fn ($n) => trim((string) $n))->filter()->values()->all();
        $leagueNames = $favorites->where('kind', 'league')->pluck('name')->map(fn ($n) => trim((string) $n))->filter()->values()->all();

        if ($teamNames === [] && $leagueNames === []) {
            return ['live' => [], 'upcoming' => [], 'recent' => [], 'news' => []];
        }

        $events = SportsEvent::query()
            ->with('league')
            ->where(function ($q) use ($teamNames, $leagueNames): void {
                if ($teamNames !== []) {
                    $q->orWhereIn('home_team', $teamNames)
                        ->orWhereIn('away_team', $teamNames);
                }
                if ($leagueNames !== []) {
                    $q->orWhereIn('league_name', $leagueNames);
                }
            })
            ->where(function ($q): void {
                $q->where('is_live', true)
                    ->orWhereBetween('starts_at', [now()->subDays(30), now()->addDays(60)]);
            })
            ->orderBy('starts_at')
            ->limit(150)
            ->get();

        $now = now();
        $live = $events->filter(fn (SportsEvent $e): bool => (bool) $e->is_live)
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $upcoming = $events->filter(fn (SportsEvent $e): bool => ! $e->is_live && $e->starts_at !== null && $e->starts_at->gte($now->copy()->subMinutes(10)))
            ->sortBy('starts_at')
            ->take(50)
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $recent = $events->filter(fn (SportsEvent $e): bool => ! $e->is_live && ($e->home_score !== null || ($e->starts_at !== null && $e->starts_at->lt($now->copy()->subHours(2)))))
            ->sortByDesc('starts_at')
            ->take(25)
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();

        $news = $this->followingNews($favorites);

        return [
            'live' => $live,
            'upcoming' => $upcoming,
            'recent' => $recent,
            'news' => $news,
        ];
    }

    /**
     * Aggregate latest ESPN news across the user's followed sports/competitions.
     *
     * @param  Collection<int, \App\Models\Sports\SportsFavorite>  $favorites
     * @return list<array{headline: string, description: ?string, url: ?string, image_url: ?string, published_at: ?string, source: string}>
     */
    private function followingNews(Collection $favorites): array
    {
        $paths = [];
        foreach ($favorites as $fav) {
            $slug = strtolower((string) $fav->sport_slug);
            $mapped = match ($slug) {
                'football', 'soccer' => ['soccer/eng.1'],
                'rugby' => ['rugby/164205', 'rugby/244293', 'rugby/180659'],
                'golf' => ['golf/pga'],
                'tennis' => ['tennis/atp'],
                'cricket' => ['cricket/8048', 'cricket/8037'],
                default => [],
            };
            foreach ($mapped as $path) {
                $paths[$path] = true;
            }
        }

        $seen = [];
        $items = [];
        foreach (array_keys($paths) as $path) {
            foreach ($this->externalStats->news($path, 6) as $article) {
                $key = $article['url'] ?? $article['headline'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = $article;
            }
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) ($b['published_at'] ?? ''), (string) ($a['published_at'] ?? '')));

        return array_slice($items, 0, 12);
    }

    /**
     * Fallback splits calculator over already-merged result arrays (when local DB is sparse).
     *
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>|null
     */
    private function computeSplitsFromArray(array $results, string $teamName): ?array
    {
        $overall = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0, 'gf' => 0, 'ga' => 0, 'clean_sheets' => 0];
        $home = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0];
        $away = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0];
        $form = [];
        $normTarget = $this->normTeam($teamName);

        foreach ($results as $e) {
            $hs = $e['home_score'] ?? null;
            $as = $e['away_score'] ?? null;
            if (! is_numeric($hs) || ! is_numeric($as)) {
                continue;
            }
            $isHome = $this->normTeam((string) ($e['home_team'] ?? '')) === $normTarget;
            $own = $isHome ? (int) $hs : (int) $as;
            $opp = $isHome ? (int) $as : (int) $hs;
            $overall['played']++;
            $overall['gf'] += $own;
            $overall['ga'] += $opp;
            if ($opp === 0) {
                $overall['clean_sheets']++;
            }
            if ($isHome) {
                $home['played']++;
            } else {
                $away['played']++;
            }
            if ($own > $opp) {
                $overall['wins']++;
                if ($isHome) {
                    $home['wins']++;
                } else {
                    $away['wins']++;
                }
                $form[] = 'W';
            } elseif ($own < $opp) {
                $overall['losses']++;
                if ($isHome) {
                    $home['losses']++;
                } else {
                    $away['losses']++;
                }
                $form[] = 'L';
            } else {
                $overall['draws']++;
                if ($isHome) {
                    $home['draws']++;
                } else {
                    $away['draws']++;
                }
                $form[] = 'D';
            }
        }

        if ($overall['played'] === 0) {
            return null;
        }

        $streakChar = $form[0] ?? null;
        $streakCount = 0;
        if ($streakChar !== null) {
            foreach ($form as $r) {
                if ($r !== $streakChar) {
                    break;
                }
                $streakCount++;
            }
        }

        return [
            'played' => $overall['played'],
            'wins' => $overall['wins'],
            'draws' => $overall['draws'],
            'losses' => $overall['losses'],
            'gf' => $overall['gf'],
            'ga' => $overall['ga'],
            'avg_gf' => round($overall['gf'] / $overall['played'], 2),
            'avg_ga' => round($overall['ga'] / $overall['played'], 2),
            'clean_sheets' => $overall['clean_sheets'],
            'streak' => $streakChar !== null ? "{$streakChar}{$streakCount}" : null,
            'home' => $home,
            'away' => $away,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $h2h
     * @return array{played: int, home_wins: int, draws: int, away_wins: int, avg_goals: float}
     */
    private function headToHeadSummary(array $h2h, string $homeTeam): array
    {
        $homeWins = 0;
        $draws = 0;
        $awayWins = 0;
        $totalGoals = 0;
        $played = 0;

        foreach ($h2h as $e) {
            $hs = $e['home_score'] ?? null;
            $as = $e['away_score'] ?? null;
            if (! is_numeric($hs) || ! is_numeric($as)) {
                continue;
            }
            $played++;
            $hs = (int) $hs;
            $as = (int) $as;
            $totalGoals += $hs + $as;
            $isRefHome = strcasecmp((string) ($e['home_team'] ?? ''), $homeTeam) === 0;
            $refScore = $isRefHome ? $hs : $as;
            $oppScore = $isRefHome ? $as : $hs;
            if ($refScore > $oppScore) {
                $homeWins++;
            } elseif ($refScore < $oppScore) {
                $awayWins++;
            } else {
                $draws++;
            }
        }

        return [
            'played' => $played,
            'home_wins' => $homeWins,
            'draws' => $draws,
            'away_wins' => $awayWins,
            'avg_goals' => $played > 0 ? round($totalGoals / $played, 2) : 0.0,
        ];
    }

    /**
     * Compute season/recent splits from completed local events.
     *
     * @return array<string, mixed>|null
     */
    private function teamSplits(string $teamName, ?int $excludeEventId = null, ?string $sportSlug = null): ?array
    {
        if (trim($teamName) === '') {
            return null;
        }

        $query = SportsEvent::query()
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where('is_live', false)
            ->when($sportSlug !== null && $sportSlug !== '', fn ($q) => $q->where('sport_slug', strtolower($sportSlug)))
            ->where(function ($q) use ($teamName): void {
                $q->where('home_team', $teamName)
                    ->orWhere('away_team', $teamName);
            });

        if ($excludeEventId !== null) {
            $query->where('id', '!=', $excludeEventId);
        }

        $matches = $query->orderByDesc('starts_at')->limit(30)->get();
        if ($matches->isEmpty()) {
            return null;
        }

        $overall = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0, 'gf' => 0, 'ga' => 0, 'clean_sheets' => 0];
        $home = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0];
        $away = ['played' => 0, 'wins' => 0, 'draws' => 0, 'losses' => 0];
        $results = [];

        foreach ($matches as $e) {
            $isHome = strcasecmp((string) $e->home_team, $teamName) === 0;
            $own = $isHome ? (int) $e->home_score : (int) $e->away_score;
            $opp = $isHome ? (int) $e->away_score : (int) $e->home_score;
            $bucket = $isHome ? 'home' : 'away';

            $overall['played']++;
            $overall['gf'] += $own;
            $overall['ga'] += $opp;
            if ($opp === 0) {
                $overall['clean_sheets']++;
            }

            if ($bucket === 'home') {
                $home['played']++;
            } else {
                $away['played']++;
            }

            if ($own > $opp) {
                $overall['wins']++;
                if ($bucket === 'home') {
                    $home['wins']++;
                } else {
                    $away['wins']++;
                }
                $results[] = 'W';
            } elseif ($own < $opp) {
                $overall['losses']++;
                if ($bucket === 'home') {
                    $home['losses']++;
                } else {
                    $away['losses']++;
                }
                $results[] = 'L';
            } else {
                $overall['draws']++;
                if ($bucket === 'home') {
                    $home['draws']++;
                } else {
                    $away['draws']++;
                }
                $results[] = 'D';
            }
        }

        $streakChar = $results[0] ?? null;
        $streakCount = 0;
        if ($streakChar !== null) {
            foreach ($results as $r) {
                if ($r !== $streakChar) {
                    break;
                }
                $streakCount++;
            }
        }

        return [
            'played' => $overall['played'],
            'wins' => $overall['wins'],
            'draws' => $overall['draws'],
            'losses' => $overall['losses'],
            'gf' => $overall['gf'],
            'ga' => $overall['ga'],
            'avg_gf' => round($overall['gf'] / $overall['played'], 2),
            'avg_ga' => round($overall['ga'] / $overall['played'], 2),
            'clean_sheets' => $overall['clean_sheets'],
            'streak' => $streakChar !== null ? "{$streakChar}{$streakCount}" : null,
            'home' => $home,
            'away' => $away,
        ];
    }

    /**
     * Unified sports search (leagues, teams, events) from local DB.
     *
     * @return array{leagues: list<array<string, mixed>>, teams: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public function search(string $query): array
    {
        $q = trim($query);
        if (mb_strlen($q) < 2) {
            return ['leagues' => [], 'teams' => [], 'events' => []];
        }

        $escaped = addcslashes($q, '%_\\');
        $like = '%'.$escaped.'%';

        $leagues = SportsLeague::query()
            ->where('name', 'like', $like)
            ->orderBy('name')
            ->limit(6)
            ->get()
            ->map(fn (SportsLeague $l): array => [
                'id' => $l->id,
                'name' => $l->name,
                'sport_slug' => $l->sport_slug,
                'badge_url' => $l->badge_url,
            ])
            ->values()
            ->all();

        $events = SportsEvent::query()
            ->with('league')
            ->where(function ($w) use ($like): void {
                $w->where('name', 'like', $like)
                    ->orWhere('home_team', 'like', $like)
                    ->orWhere('away_team', 'like', $like)
                    ->orWhere('league_name', 'like', $like);
            })
            ->orderByDesc('is_live')
            ->orderByDesc('starts_at')
            ->limit(8)
            ->get();

        $teamsMap = [];
        foreach ($events as $ev) {
            foreach ([['home_team', 'home_badge_url'], ['away_team', 'away_badge_url']] as [$tk, $bk]) {
                $name = $ev->{$tk};
                if (! is_string($name) || $name === '' || stripos($name, $q) === false) {
                    continue;
                }
                $key = mb_strtolower($name);
                if (! isset($teamsMap[$key])) {
                    $teamsMap[$key] = [
                        'name' => $name,
                        'badge_url' => $ev->{$bk},
                        'sport_slug' => $ev->sport_slug,
                        'league_name' => $ev->league_name,
                    ];
                }
            }
        }

        return [
            'leagues' => $leagues,
            'teams' => array_slice(array_values($teamsMap), 0, 8),
            'events' => $events->map(fn (SportsEvent $e): array => $this->serializeEvent($e))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function safeStats(SportsEvent $event): array
    {
        try {
            return $this->matchday->eventStats($event);
        } catch (\Throwable) {
            return [
                'available' => false,
                'clock' => $event->live_clock,
                'note' => 'Live stats feed is temporarily unavailable.',
                'venue' => $event->venue,
                'referee' => null,
                'attendance' => null,
                'stats' => [],
                'timeline' => [],
                'lineups' => ['home' => [], 'away' => []],
                'table' => null,
            ];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function headToHead(SportsEvent $event): array
    {
        $home = $event->home_team;
        $away = $event->away_team;
        if (! $home || ! $away) {
            return [];
        }

        return SportsEvent::query()
            ->where('id', '!=', $event->id)
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where(function ($q) use ($home, $away): void {
                $q->where(fn ($sub) => $sub->where('home_team', $home)->where('away_team', $away))
                    ->orWhere(fn ($sub) => $sub->where('home_team', $away)->where('away_team', $home));
            })
            ->orderByDesc('starts_at')
            ->limit(5)
            ->get()
            ->map(fn (SportsEvent $e): array => $this->serializeEvent($e))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function teamForm(string $teamName, ?int $excludeEventId = null): array
    {
        if (trim($teamName) === '') {
            return [];
        }

        $query = SportsEvent::query()
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->where('is_live', false)
            ->where(function ($q) use ($teamName): void {
                $q->where('home_team', $teamName)
                    ->orWhere('away_team', $teamName);
            });

        if ($excludeEventId !== null) {
            $query->where('id', '!=', $excludeEventId);
        }

        return $query
            ->orderByDesc('starts_at')
            ->limit(5)
            ->get()
            ->map(function (SportsEvent $e) use ($teamName): array {
                $isHome = strcasecmp((string) $e->home_team, $teamName) === 0;
                $own = $isHome ? (int) $e->home_score : (int) $e->away_score;
                $opp = $isHome ? (int) $e->away_score : (int) $e->home_score;
                $res = $own > $opp ? 'W' : ($own < $opp ? 'L' : 'D');

                return [
                    'event_id' => $e->id,
                    'result' => $res,
                    'score' => "{$e->home_score}–{$e->away_score}",
                    'opponent' => $isHome ? $e->away_team : $e->home_team,
                    'date' => $e->starts_at?->toDateString() ?? $e->event_date?->toDateString(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function leagueTableSnippet(SportsEvent $event): ?array
    {
        if (! $event->sports_league_id) {
            return null;
        }

        $standing = SportsStanding::query()
            ->where('sports_league_id', $event->sports_league_id)
            ->orderByDesc('synced_at')
            ->first();

        $standingRows = is_array($standing?->rows) ? $standing->rows : [];
        $season = $standing?->season;
        if (count($standingRows) <= 5) {
            $espnPath = $this->externalStats->espnPathForLeague($event->league);
            if ($espnPath !== null) {
                $espn = $this->externalStats->leagueStandings($espnPath);
                if ($espn['rows'] !== []) {
                    $standingRows = $this->externalStats->mergeStandings($espn['rows'], $standingRows);
                    $season = $espn['season'] ?? $season;
                }
            }
        }

        if ($standingRows === []) {
            return null;
        }

        $rows = $this->normalizeStandingRows($standingRows, collect());
        foreach ($rows as &$row) {
            $row['is_focused'] = in_array(mb_strtolower((string) $row['team']), [
                mb_strtolower((string) $event->home_team),
                mb_strtolower((string) $event->away_team),
            ], true);
        }

        return [
            'season' => $season,
            'league_name' => $event->league_name ?? $event->league?->name,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<int, mixed>  $rawRows
     * @param  Collection<int, SportsEvent>  $liveMatches
     * @return list<array<string, mixed>>
     */
    private function normalizeStandingRows(array $rawRows, Collection $liveMatches): array
    {
        $liveByTeam = [];
        foreach ($liveMatches as $m) {
            if ($m->home_team) {
                $liveByTeam[mb_strtolower($m->home_team)] = $m;
            }
            if ($m->away_team) {
                $liveByTeam[mb_strtolower($m->away_team)] = $m;
            }
        }

        $out = [];
        foreach ($rawRows as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            $team = (string) ($r['strTeam'] ?? $r['team'] ?? '');
            if ($team === '') {
                continue;
            }
            $live = $liveByTeam[mb_strtolower($team)] ?? null;
            $out[] = [
                'rank' => (int) ($r['intRank'] ?? $r['rank'] ?? ($i + 1)),
                'old_rank' => (int) ($r['intRank'] ?? $r['rank'] ?? ($i + 1)),
                'rank_delta' => 0,
                'team' => $team,
                'badge_url' => $r['strBadge'] ?? $r['strTeamBadge'] ?? $r['badge_url'] ?? null,
                'played' => (int) ($r['intPlayed'] ?? $r['played'] ?? 0),
                'won' => (int) ($r['intWin'] ?? $r['won'] ?? 0),
                'drawn' => (int) ($r['intDraw'] ?? $r['drawn'] ?? 0),
                'lost' => (int) ($r['intLoss'] ?? $r['lost'] ?? 0),
                'gd' => (int) ($r['intGoalDifference'] ?? $r['gd'] ?? 0),
                'points' => (int) ($r['intPoints'] ?? $r['points'] ?? 0),
                'is_live' => $live !== null,
                'is_focused' => false,
                'live_score' => $live !== null && $live->home_score !== null && $live->away_score !== null
                    ? "{$live->home_score}–{$live->away_score}"
                    : null,
                'live_clock' => $live?->live_clock,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, SportsEvent>  $localEvents
     * @return array<string, mixed>
     */
    private function resolveProfile(string $query, bool $isNumeric, Collection $localEvents, ?string $sportHint = null): array
    {
        $first = $localEvents->first();
        $isHome = $first && strcasecmp((string) $first->home_team, $query) === 0;
        $fallbackBadge = $first ? ($isHome ? $first->home_badge_url : $first->away_badge_url) : null;
        $fallbackSport = $first?->sport_slug ?? ($sportHint !== null ? strtolower($sportHint) : null);
        $fallbackLeague = $first?->league_name ?? $first?->league?->name;
        $fallbackLeagueId = $first?->sports_league_id;

        $sportKey = $fallbackSport !== null ? ':'.$fallbackSport : '';
        $cacheKey = 'sports:team:profile:'.($isNumeric ? 'id:' : 'q:').md5(mb_strtolower($query).$sportKey);
        $external = Cache::remember($cacheKey, 43200, function () use ($query, $isNumeric, $fallbackSport): ?array {
            try {
                if ($isNumeric) {
                    $team = $this->sportsDb->lookupTeam((int) $query);
                    if ($team) {
                        return ['kind' => 'team', 'data' => $team];
                    }
                    $player = $this->sportsDb->lookupPlayer((int) $query);

                    return $player ? ['kind' => 'player', 'data' => $player] : null;
                }

                if (in_array($fallbackSport, ['tennis', 'darts', 'golf'], true)) {
                    $players = $this->sportsDb->searchPlayers($query);
                    if (isset($players[0])) {
                        return ['kind' => 'player', 'data' => $players[0]];
                    }
                }

                $teams = $this->sportsDb->searchTeams($query);
                if ($fallbackSport !== null) {
                    $target = strtolower($fallbackSport) === 'football' ? 'soccer' : strtolower($fallbackSport);
                    foreach ($teams as $t) {
                        $ts = strtolower((string) ($t['strSport'] ?? ''));
                        if ($ts !== '' && (str_contains($ts, $target) || str_contains($target, $ts))) {
                            return ['kind' => 'team', 'data' => $t];
                        }
                    }

                    // For rugby national sides (e.g. "France", "Ireland"), retry with " Rugby".
                    if ($target === 'rugby' && ! str_contains(strtolower($query), 'rugby')) {
                        $rugbyTeams = $this->sportsDb->searchTeams("{$query} Rugby");
                        foreach ($rugbyTeams as $t) {
                            $ts = strtolower((string) ($t['strSport'] ?? ''));
                            if ($ts !== '' && str_contains($ts, 'rugby')) {
                                return ['kind' => 'team', 'data' => $t];
                            }
                        }
                    }
                }
                if (isset($teams[0])) {
                    return ['kind' => 'team', 'data' => $teams[0]];
                }

                $players = $this->sportsDb->searchPlayers($query);

                return isset($players[0]) ? ['kind' => 'player', 'data' => $players[0]] : null;
            } catch (\Throwable) {
                return null;
            }
        });

        $data = is_array($external['data'] ?? null) ? $external['data'] : [];
        $kind = (string) ($external['kind'] ?? 'team');

        if ($kind === 'player' && $data !== []) {
            return [
                'kind' => 'player',
                'sportsdb_team_id' => null,
                'espn_id' => isset($data['idESPN']) && $data['idESPN'] !== '' ? (string) $data['idESPN'] : null,
                'name' => $data['strPlayer'] ?? $query,
                'badge_url' => $data['strCutout'] ?? $data['strThumb'] ?? $fallbackBadge,
                'banner_url' => $data['strFanart1'] ?? $data['strFanart2'] ?? $data['strBanner'] ?? null,
                'jersey_url' => $data['strRender'] ?? null,
                'sport_slug' => $fallbackSport ?? strtolower((string) ($data['strSport'] ?? '')),
                'league_name' => $fallbackLeague ?? ($data['strTeam'] ?? null),
                'league_id' => $fallbackLeagueId,
                'stadium' => $data['strTeam'] ?? ($data['strBirthLocation'] ?? null),
                'formed_year' => $data['dateBorn'] ?? null,
                'country' => $data['strNationality'] ?? null,
                'description' => $data['strDescriptionEN'] ?? null,
                'website' => $data['strWebsite'] ?? null,
                'vitals' => [
                    'number' => $data['strNumber'] ?? null,
                    'position' => $data['strPosition'] ?? null,
                    'height' => $data['strHeight'] ?? null,
                    'weight' => $data['strWeight'] ?? null,
                    'foot' => $data['strSide'] ?? null,
                    'value' => $data['strSigning'] ?? null,
                    'national_team' => $data['strTeam2'] ?? null,
                ],
            ];
        }

        return [
            'kind' => 'team',
            'sportsdb_team_id' => isset($data['idTeam']) ? (int) $data['idTeam'] : null,
            'name' => $data['strTeam'] ?? $query,
            'badge_url' => $data['strBadge'] ?? $data['strTeamBadge'] ?? $fallbackBadge,
            'banner_url' => $data['strFanart1'] ?? $data['strFanart2'] ?? $data['strBanner'] ?? null,
            'jersey_url' => $data['strEquipment'] ?? $data['strJersey'] ?? null,
            'sport_slug' => $fallbackSport ?? strtolower((string) ($data['strSport'] ?? '')),
            'league_name' => $fallbackLeague ?? ($data['strLeague'] ?? null),
            'league_id' => $fallbackLeagueId,
            'stadium' => $data['strStadium'] ?? null,
            'formed_year' => $data['intFormedYear'] ?? null,
            'country' => $data['strCountry'] ?? null,
            'description' => $data['strDescriptionEN'] ?? null,
            'website' => $data['strWebsite'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  Collection<int, SportsEvent>  $localEvents
     */
    private function resolveTeamEspnPath(array $profile, Collection $localEvents): ?string
    {
        $leagueId = $profile['league_id'] ?? null;
        if (is_int($leagueId) && $leagueId > 0) {
            $league = SportsLeague::query()->find($leagueId);
            $path = $this->externalStats->espnPathForLeague($league);
            if ($path !== null) {
                return $path;
            }
        }

        foreach ($localEvents as $ev) {
            $path = $this->externalStats->espnPathForLeague($ev->league);
            if ($path !== null) {
                return $path;
            }
        }

        $leagueName = is_string($profile['league_name'] ?? null) ? trim($profile['league_name']) : '';
        if ($leagueName !== '') {
            $league = SportsLeague::query()->where('name', $leagueName)->first();
            $path = $this->externalStats->espnPathForLeague($league);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Merge local DB events with external schedule items, keeping local rows (with real DB IDs) on matching date+opponent.
     *
     * @param  list<array<string, mixed>>  $local
     * @param  list<array<string, mixed>>  $external
     * @return list<array<string, mixed>>
     */
    private function mergeScheduleLists(array $local, array $external, bool $ascending): array
    {
        if ($external === []) {
            return $local;
        }

        $seen = [];
        foreach ($local as $item) {
            $date = substr((string) ($item['event_date'] ?? $item['starts_at'] ?? ''), 0, 10);
            $key = $date.'|'.$this->normTeam((string) ($item['home_team'] ?? '')).'|'.$this->normTeam((string) ($item['away_team'] ?? ''));
            $seen[$key] = true;
        }

        $merged = $local;
        foreach ($external as $item) {
            $date = substr((string) ($item['event_date'] ?? $item['starts_at'] ?? ''), 0, 10);
            $key = $date.'|'.$this->normTeam((string) ($item['home_team'] ?? '')).'|'.$this->normTeam((string) ($item['away_team'] ?? ''));
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $merged[] = $item;
            }
        }

        usort($merged, fn (array $a, array $b): int => $ascending
            ? strcmp((string) ($a['starts_at'] ?? ''), (string) ($b['starts_at'] ?? ''))
            : strcmp((string) ($b['starts_at'] ?? ''), (string) ($a['starts_at'] ?? '')));

        return array_slice($merged, 0, 12);
    }

    private function normTeam(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = (string) preg_replace('/\b(fc|cf|afc|sc|ac|as|bv|sv|rb|club|deportivo|football club)\b/u', '', $s);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /**
     * @return array{upcoming: list<array<string, mixed>>, results: list<array<string, mixed>>}
     */
    private function fetchCachedSportsDbSchedule(int $teamDbId, string $sportSlug): array
    {
        $cacheKey = "sports:sdb:schedule:{$teamDbId}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && (($cached['upcoming'] ?? []) !== [] || ($cached['results'] ?? []) !== [])) {
            return $cached;
        }

        $mapEvent = fn (array $e): array => [
            'id' => 0,
            'sportsdb_id' => isset($e['idEvent']) ? (int) $e['idEvent'] : 0,
            'sports_league_id' => null,
            'sport_slug' => $sportSlug,
            'name' => (string) ($e['strEvent'] ?? ''),
            'league_name' => $e['strLeague'] ?? null,
            'league_badge_url' => null,
            'starts_at' => $e['strTimestamp'] ?? $e['dateEvent'] ?? null,
            'event_date' => $e['dateEvent'] ?? null,
            'home_team' => $e['strHomeTeam'] ?? null,
            'away_team' => $e['strAwayTeam'] ?? null,
            'home_badge_url' => $e['strHomeTeamBadge'] ?? null,
            'away_badge_url' => $e['strAwayTeamBadge'] ?? null,
            'home_score' => isset($e['intHomeScore']) && is_numeric($e['intHomeScore']) ? (int) $e['intHomeScore'] : null,
            'away_score' => isset($e['intAwayScore']) && is_numeric($e['intAwayScore']) ? (int) $e['intAwayScore'] : null,
            'is_live' => false,
            'live_clock' => null,
            'status' => (string) ($e['strStatus'] ?? ''),
            'venue' => $e['strVenue'] ?? null,
            'country' => $e['strCountry'] ?? null,
        ];

        try {
            $upcoming = array_map($mapEvent, $this->sportsDb->nextTeamEvents($teamDbId));
        } catch (\Throwable) {
            $upcoming = [];
        }

        try {
            $results = array_map($mapEvent, $this->sportsDb->lastTeamEvents($teamDbId));
        } catch (\Throwable) {
            $results = [];
        }

        $result = ['upcoming' => $upcoming, 'results' => $results];
        if ($upcoming !== [] || $results !== []) {
            Cache::put($cacheKey, $result, 900);
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchCachedRoster(int $teamDbId): array
    {
        return Cache::remember("sports:team:roster:{$teamDbId}", 43200, function () use ($teamDbId): array {
            try {
                $raw = $this->sportsDb->listTeamPlayers($teamDbId);
                $out = [];
                foreach (array_slice($raw, 0, 40) as $p) {
                    if (! is_array($p)) {
                        continue;
                    }
                    $out[] = [
                        'id' => isset($p['idPlayer']) ? (int) $p['idPlayer'] : null,
                        'name' => (string) ($p['strPlayer'] ?? ''),
                        'position' => (string) ($p['strPosition'] ?? ''),
                        'jersey' => (string) ($p['strNumber'] ?? ''),
                        'nationality' => (string) ($p['strNationality'] ?? ''),
                        'thumb_url' => $p['strCutout'] ?? $p['strThumb'] ?? null,
                    ];
                }

                return $out;
            } catch (\Throwable) {
                return [];
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function teamStandings(string $teamName): array
    {
        if (trim($teamName) === '') {
            return [];
        }

        $standings = SportsStanding::query()->with('league')->orderByDesc('synced_at')->limit(40)->get();
        $found = [];
        $seenLeagues = [];

        foreach ($standings as $st) {
            if (isset($seenLeagues[$st->sports_league_id])) {
                continue;
            }
            foreach ((array) $st->rows as $i => $r) {
                if (! is_array($r)) {
                    continue;
                }
                $name = (string) ($r['strTeam'] ?? $r['team'] ?? '');
                if (strcasecmp($name, $teamName) !== 0) {
                    continue;
                }
                $seenLeagues[$st->sports_league_id] = true;
                $found[] = [
                    'league_id' => $st->sports_league_id,
                    'league_name' => $st->league?->name,
                    'league_badge_url' => $st->league?->badge_url,
                    'season' => $st->season,
                    'rank' => (int) ($r['intRank'] ?? $r['rank'] ?? ($i + 1)),
                    'played' => (int) ($r['intPlayed'] ?? $r['played'] ?? 0),
                    'won' => (int) ($r['intWin'] ?? $r['won'] ?? 0),
                    'drawn' => (int) ($r['intDraw'] ?? $r['drawn'] ?? 0),
                    'lost' => (int) ($r['intLoss'] ?? $r['lost'] ?? 0),
                    'gd' => (int) ($r['intGoalDifference'] ?? $r['gd'] ?? 0),
                    'points' => (int) ($r['intPoints'] ?? $r['points'] ?? 0),
                ];
                break;
            }
        }

        return $found;
    }

    private function hasTeams(SportsEvent $event): bool
    {
        return trim((string) $event->home_team) !== '' && trim((string) $event->away_team) !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeEvent(SportsEvent $e): array
    {
        return [
            'id' => $e->id,
            'sportsdb_id' => $e->sportsdb_id,
            'sports_league_id' => $e->sports_league_id,
            'sport_slug' => $e->sport_slug,
            'name' => $e->name,
            'league_name' => $e->league_name ?? $e->league?->name,
            'league_badge_url' => $e->league_badge_url ?? $e->league?->badge_url,
            'event_date' => $e->starts_at?->toDateString() ?? $e->event_date?->toDateString(),
            'starts_at' => $e->starts_at?->toIso8601String(),
            'status' => $e->status,
            'is_live' => (bool) $e->is_live,
            'live_clock' => $e->live_clock,
            'home_team' => $e->home_team,
            'away_team' => $e->away_team,
            'home_badge_url' => $e->home_badge_url,
            'away_badge_url' => $e->away_badge_url,
            'home_score' => $e->home_score,
            'away_score' => $e->away_score,
            'venue' => $e->venue,
            'country' => $e->country,
            'result_text' => SportsResultText::clean($e->result_text),
        ];
    }
}
