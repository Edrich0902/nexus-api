<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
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
        private readonly EspnIntegration $espn,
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
        $form = $hasTeams ? [
            'home' => $this->teamForm($event->home_team ?? '', $event->id),
            'away' => $this->teamForm($event->away_team ?? '', $event->id),
        ] : ['home' => [], 'away' => []];

        $leaderboard = $event->sport_slug === 'golf'
            ? $this->golfLeaderboard($event)
            : [];

        $sets = $event->sport_slug === 'tennis'
            ? $this->tennisSets($event)
            : [];

        return [
            'event' => $this->serializeEvent($event),
            'mode' => $mode,
            'live' => $stats,
            'h2h' => $h2h,
            'form' => $form,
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

        $liveMatches = SportsEvent::query()
            ->where('sports_league_id', $league->id)
            ->where('is_live', true)
            ->get();

        $rows = $this->normalizeStandingRows($latestStanding?->rows ?? [], $liveMatches);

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
                'season' => $latestStanding?->season ?? ($meta['current_season'] ?? null),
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
    public function teamDetail(string $slug): array
    {
        $decoded = trim(urldecode($slug));
        $isNumeric = ctype_digit($decoded);

        $localEvents = $isNumeric
            ? collect()
            : SportsEvent::query()
                ->with('league')
                ->where(function ($q) use ($decoded): void {
                    $q->where('home_team', $decoded)
                        ->orWhere('away_team', $decoded)
                        ->orWhere('home_team', 'like', $decoded)
                        ->orWhere('away_team', 'like', $decoded);
                })
                ->orderByDesc('starts_at')
                ->limit(40)
                ->get();

        $profile = $this->resolveProfile($decoded, $isNumeric, $localEvents);
        $canonicalName = (string) ($profile['name'] ?? $decoded);

        if ($localEvents->isEmpty() && $canonicalName !== '') {
            $localEvents = SportsEvent::query()
                ->with('league')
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
        $standings = $this->teamStandings($canonicalName);

        $roster = [];
        $teamDbId = $profile['sportsdb_team_id'] ?? null;
        if (is_int($teamDbId) && $teamDbId > 0) {
            $roster = $this->fetchCachedRoster($teamDbId);
        }

        $playerStats = [];
        $espnId = $profile['espn_id'] ?? null;
        if (($profile['kind'] ?? 'team') === 'player' && is_string($espnId) && $espnId !== '') {
            $playerStats = $this->fetchCachedAthleteStats((string) ($profile['sport_slug'] ?? 'soccer'), $espnId);
        }

        return [
            'profile' => $profile,
            'standings' => $standings,
            'form' => $form,
            'upcoming' => $upcoming,
            'results' => $results,
            'roster' => $roster,
            'player_stats' => $playerStats,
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

        $like = '%'.$q.'%';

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

        if (! $standing || ! is_array($standing->rows) || $standing->rows === []) {
            return null;
        }

        $rows = $this->normalizeStandingRows($standing->rows, collect());
        foreach ($rows as &$row) {
            $row['is_focused'] = in_array(mb_strtolower((string) $row['team']), [
                mb_strtolower((string) $event->home_team),
                mb_strtolower((string) $event->away_team),
            ], true);
        }

        return [
            'season' => $standing->season,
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
    private function resolveProfile(string $query, bool $isNumeric, Collection $localEvents): array
    {
        $first = $localEvents->first();
        $isHome = $first && strcasecmp((string) $first->home_team, $query) === 0;
        $fallbackBadge = $first ? ($isHome ? $first->home_badge_url : $first->away_badge_url) : null;
        $fallbackSport = $first?->sport_slug;
        $fallbackLeague = $first?->league_name ?? $first?->league?->name;
        $fallbackLeagueId = $first?->sports_league_id;

        $external = Cache::remember('sports:team:profile:'.Str::slug($query ?: 'x'), 43200, function () use ($query, $isNumeric, $fallbackSport): ?array {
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
     * @return list<array<string, mixed>>
     */
    private function fetchCachedAthleteStats(string $sport, string $espnId): array
    {
        return Cache::remember("sports:athlete:stats:{$sport}:{$espnId}", 21600, function () use ($sport, $espnId): array {
            $raw = $this->espn->athleteStats($sport, $espnId);
            $categories = $raw['categories'] ?? [];
            if (! is_array($categories)) {
                return [];
            }

            $out = [];
            foreach ($categories as $cat) {
                if (! is_array($cat)) {
                    continue;
                }
                $labels = array_values(array_map('strval', (array) ($cat['labels'] ?? [])));
                $rows = [];
                foreach ((array) ($cat['statistics'] ?? []) as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $season = $row['season']['displayName'] ?? $row['season']['year'] ?? null;
                    $stats = array_values(array_map('strval', (array) ($row['stats'] ?? [])));
                    if ($stats === []) {
                        continue;
                    }
                    $rows[] = [
                        'season' => $season !== null ? (string) $season : '—',
                        'stats' => $stats,
                    ];
                }
                if ($labels !== [] && $rows !== []) {
                    $out[] = [
                        'title' => (string) ($cat['displayName'] ?? $cat['name'] ?? 'Stats'),
                        'labels' => $labels,
                        'rows' => array_reverse($rows),
                        'totals' => isset($cat['totals']) && is_array($cat['totals'])
                            ? array_values(array_map('strval', $cat['totals']))
                            : [],
                    ];
                }
            }

            return $out;
        });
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

    /**
     * @return list<array<string, mixed>>
     */
    private function golfLeaderboard(SportsEvent $event): array
    {
        $path = $this->espnPathFor($event);
        if (! $path) {
            return [];
        }

        return Cache::remember("sports:golf:lb:{$event->id}", 300, function () use ($event, $path): array {
            $events = $this->espn->scoreboard($path);
            $target = strtolower($event->name);
            $matched = null;
            foreach ($events as $ev) {
                $eName = strtolower((string) ($ev['name'] ?? ''));
                if ($eName !== '' && (str_contains($eName, $target) || str_contains($target, $eName))) {
                    $matched = $ev;
                    break;
                }
            }
            $competitors = $matched['competitions'][0]['competitors'] ?? [];
            if (! is_array($competitors)) {
                return [];
            }

            $rows = [];
            foreach (array_slice($competitors, 0, 25) as $idx => $c) {
                if (! is_array($c)) {
                    continue;
                }
                $lines = [];
                foreach ((array) ($c['linescores'] ?? []) as $ls) {
                    if (is_array($ls)) {
                        $lines[] = (string) ($ls['displayValue'] ?? $ls['value'] ?? '—');
                    }
                }
                $rows[] = [
                    'rank' => (int) ($c['order'] ?? ($idx + 1)),
                    'name' => (string) ($c['athlete']['displayName'] ?? $c['athlete']['fullName'] ?? '—'),
                    'score' => (string) ($c['score'] ?? '—'),
                    'country' => $c['athlete']['flag']['alt'] ?? null,
                    'rounds' => $lines,
                ];
            }

            return $rows;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tennisSets(SportsEvent $event): array
    {
        $path = $this->espnPathFor($event);
        if (! $path) {
            return [];
        }

        return Cache::remember("sports:tennis:sets:{$event->id}", 120, function () use ($event, $path): array {
            $events = $this->espn->scoreboard($path);
            $home = strtolower((string) $event->home_team);
            foreach ($events as $ev) {
                $comps = $ev['competitions'][0]['competitors'] ?? [];
                if (! is_array($comps)) {
                    continue;
                }
                $names = strtolower(implode(' ', array_map(fn ($c) => (string) ($c['athlete']['displayName'] ?? ''), $comps)));
                if ($home !== '' && str_contains($names, $home)) {
                    $out = [];
                    foreach ($comps as $c) {
                        if (! is_array($c)) {
                            continue;
                        }
                        $sets = [];
                        foreach ((array) ($c['linescores'] ?? []) as $ls) {
                            if (is_array($ls)) {
                                $sets[] = (string) ($ls['value'] ?? '—');
                            }
                        }
                        $out[] = [
                            'player' => (string) ($c['athlete']['displayName'] ?? '—'),
                            'winner' => (bool) ($c['winner'] ?? false),
                            'sets' => $sets,
                        ];
                    }

                    return $out;
                }
            }

            return [];
        });
    }

    private function espnPathFor(SportsEvent $event): ?string
    {
        $leagueId = $event->league?->sportsdb_id;
        if ($leagueId === null) {
            return null;
        }
        /** @var array<int|string, string> $map */
        $map = config('services.sportsdb.espn_paths', []);
        $path = $map[$leagueId] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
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
