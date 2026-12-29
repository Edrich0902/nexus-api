<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsStanding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class MatchdayService
{
    private const EXCLUDED_UPCOMING_STATUSES = [
        'match finished',
        'finished',
        'ft',
        'aet',
        'pen',
        'final',
        'postponed',
        'cancelled',
        'abandoned',
    ];

    public function __construct(
        private readonly EspnIntegration $espn,
        private readonly SportsExternalStatsService $externalStats,
    ) {}

    /**
     * @return array{live: Collection<int, SportsEvent>, upcoming: Collection<int, SportsEvent>}
     */
    public function overview(): array
    {
        $live = $this->dedupeEvents(
            SportsEvent::query()
                ->with('league')
                ->where('is_live', true)
                ->orderByDesc('is_major')
                ->orderBy('starts_at')
                ->limit(60)
                ->get()
        )->take(24)->values();

        $upcoming = $this->dedupeEvents(
            SportsEvent::query()
                ->with('league')
                ->where('is_live', false)
                ->where('starts_at', '>=', now()->subMinutes(10))
                ->where(function ($q): void {
                    $q->whereNull('status')
                        ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('LOWER(status)'), self::EXCLUDED_UPCOMING_STATUSES);
                })
                ->orderBy('starts_at')
                ->limit(40)
                ->get()
        )->take(12)->values();

        return [
            'live' => $live,
            'upcoming' => $upcoming,
        ];
    }

    /**
     * Collapse duplicate fixture rows (e.g. synced from multiple feeds or date-shifted).
     *
     * @param  Collection<int, SportsEvent>  $events
     * @return Collection<int, SportsEvent>
     */
    private function dedupeEvents(Collection $events): Collection
    {
        $seen = [];
        $out = collect();

        foreach ($events as $event) {
            $sport = strtolower(trim((string) $event->sport_slug));
            if ($sport === 'soccer') {
                $sport = 'football';
            }
            $home = $this->norm($event->home_team);
            $away = $this->norm($event->away_team);
            $date = $event->event_date?->toDateString()
                ?? $event->starts_at?->toDateString()
                ?? '';

            if ($home !== '' && $away !== '') {
                $pair = [$home, $away];
                sort($pair);
                $key = "{$sport}:{$pair[0]}:{$pair[1]}:{$date}";
            } else {
                $name = $this->norm($event->name);
                $key = "{$sport}:solo:{$name}:{$date}";
            }

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out->push($event);
        }

        return $out;
    }

    /**
     * Fetch & normalize realtime stats/timeline from ESPN summary JSON for a single match.
     * Cached briefly per event so focused polling stays light on ESPN.
     *
     * @return array<string, mixed>
     */
    public function eventStats(SportsEvent $event): array
    {
        $event->loadMissing('league');

        return Cache::remember("sports:matchday:stats:{$event->id}", 20, function () use ($event): array {
            $path = $this->espnPathFor($event);
            if ($path === null) {
                return $this->emptyPayload($event, 'Realtime stats are not available for this league.');
            }

            $espnEventId = $this->resolveEspnEventId($event, $path);
            if ($espnEventId === null) {
                return $this->emptyPayload($event, 'Waiting for live feed from ESPN.');
            }

            $summary = $this->espn->summary($path, $espnEventId);
            if ($summary === []) {
                return $this->emptyPayload($event, 'Live stats feed is temporarily unavailable.');
            }

            return $this->normalizeSummary($event, $summary);
        });
    }

    private function espnPathFor(SportsEvent $event): ?string
    {
        $sportsDbLeagueId = $event->league?->sportsdb_id;
        if ($sportsDbLeagueId === null) {
            return null;
        }

        /** @var array<int|string, string> $espnPaths */
        $espnPaths = config('services.sportsdb.espn_paths', []);
        $path = $espnPaths[$sportsDbLeagueId] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    private function resolveEspnEventId(SportsEvent $event, string $path): ?string
    {
        $existing = $event->raw['espn_event_id'] ?? null;
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $homeNorm = $this->norm($event->home_team);
        $awayNorm = $this->norm($event->away_team);
        if ($homeNorm === '' || $awayNorm === '') {
            return null;
        }

        foreach ($this->espn->scoreboard($path) as $raw) {
            $comp = $raw['competitions'][0] ?? null;
            if (! is_array($comp)) {
                continue;
            }

            $eventDate = $event->event_date?->toDateString();
            if ($eventDate !== null && is_string($raw['date'] ?? null)) {
                try {
                    $espnDate = Carbon::parse($raw['date'])->toDateString();
                    if (abs(Carbon::parse($eventDate)->diffInDays(Carbon::parse($espnDate))) > 1) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Ignore invalid dates.
                }
            }

            $homeName = '';
            $awayName = '';
            foreach ($comp['competitors'] ?? [] as $c) {
                if (! is_array($c)) {
                    continue;
                }
                $name = $this->norm($c['team']['displayName'] ?? $c['team']['name'] ?? null);
                if (($c['homeAway'] ?? null) === 'home') {
                    $homeName = $name;
                } elseif (($c['homeAway'] ?? null) === 'away') {
                    $awayName = $name;
                }
            }

            if ($this->teamsMatch($homeNorm, $homeName) && $this->teamsMatch($awayNorm, $awayName)) {
                $id = isset($raw['id']) ? (string) $raw['id'] : null;
                if ($id !== null && $id !== '') {
                    $rawData = is_array($event->raw) ? $event->raw : [];
                    $rawData['espn_event_id'] = $id;
                    $event->forceFill(['raw' => $rawData])->save();

                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function normalizeSummary(SportsEvent $event, array $summary): array
    {
        $headerComp = $summary['header']['competitions'][0] ?? [];
        $competitors = is_array($headerComp['competitors'] ?? null) ? $headerComp['competitors'] : [];

        $homeTeamId = null;
        $awayTeamId = null;
        foreach ($competitors as $c) {
            if (! is_array($c)) {
                continue;
            }
            $tid = isset($c['team']['id']) ? (string) $c['team']['id'] : null;
            if (($c['homeAway'] ?? null) === 'home') {
                $homeTeamId = $tid;
            } elseif (($c['homeAway'] ?? null) === 'away') {
                $awayTeamId = $tid;
            }
        }

        $stats = $this->extractTeamStats($summary['boxscore']['teams'] ?? [], $homeTeamId, $awayTeamId);
        $timeline = $this->extractTimeline($summary['keyEvents'] ?? [], $homeTeamId, $awayTeamId);
        $lineups = $this->extractLineups($summary['rosters'] ?? [], $homeTeamId, $awayTeamId);

        $venue = $summary['gameInfo']['venue']['fullName'] ?? $event->venue;
        $attendance = isset($summary['gameInfo']['attendance']) && is_numeric($summary['gameInfo']['attendance'])
            ? (int) $summary['gameInfo']['attendance']
            : null;
        $referee = $summary['gameInfo']['officials'][0]['displayName'] ?? null;
        $clock = $headerComp['status']['type']['shortDetail'] ?? $event->live_clock;

        return [
            'available' => $stats !== [] || $timeline !== [] || $lineups['home'] !== [] || $lineups['away'] !== [],
            'clock' => is_string($clock) ? $clock : null,
            'note' => null,
            'venue' => is_string($venue) ? $venue : null,
            'referee' => is_string($referee) ? $referee : null,
            'attendance' => $attendance,
            'stats' => $stats,
            'timeline' => $timeline,
            'lineups' => $lineups,
            'table' => $this->buildLiveTable($event),
        ];
    }

    /**
     * @param  mixed  $teams
     * @return list<array{label: string, home: float|null, away: float|null, display_home: string, display_away: string}>
     */
    private function extractTeamStats(mixed $teams, ?string $homeTeamId, ?string $awayTeamId): array
    {
        if (! is_array($teams) || count($teams) < 2) {
            return [];
        }

        $homeStats = [];
        $awayStats = [];

        foreach ($teams as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $tid = isset($entry['team']['id']) ? (string) $entry['team']['id'] : null;
            $side = ($homeTeamId !== null && $tid === $homeTeamId) || ($homeTeamId === null && $idx === 0)
                ? 'home'
                : (($awayTeamId !== null && $tid === $awayTeamId) || ($awayTeamId === null && $idx === 1) ? 'away' : null);

            if ($side === null) {
                continue;
            }

            foreach ($entry['statistics'] ?? [] as $stat) {
                if (! is_array($stat)) {
                    continue;
                }
                $key = (string) ($stat['name'] ?? $stat['label'] ?? '');
                if ($key === '') {
                    continue;
                }
                $label = (string) ($stat['label'] ?? $stat['name'] ?? $key);
                $display = (string) ($stat['displayValue'] ?? '');
                $num = is_numeric($stat['value'] ?? null)
                    ? (float) $stat['value']
                    : (is_numeric($display) ? (float) $display : null);

                $row = ['label' => $label, 'display' => $display, 'num' => $num];
                if ($side === 'home') {
                    $homeStats[$key] = $row;
                } else {
                    $awayStats[$key] = $row;
                }
            }
        }

        $out = [];
        foreach ($homeStats as $key => $h) {
            $a = $awayStats[$key] ?? null;
            if ($a === null) {
                continue;
            }
            $out[] = [
                'label' => $h['label'],
                'home' => $h['num'],
                'away' => $a['num'],
                'display_home' => $h['display'],
                'display_away' => $a['display'],
            ];
            if (count($out) >= 10) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $keyEvents
     * @return list<array{time: string, side: string, kind: string, text: string}>
     */
    private function extractTimeline(mixed $keyEvents, ?string $homeTeamId, ?string $awayTeamId): array
    {
        if (! is_array($keyEvents)) {
            return [];
        }

        $out = [];
        foreach (array_reverse($keyEvents) as $ev) {
            if (! is_array($ev)) {
                continue;
            }
            $tid = isset($ev['team']['id']) ? (string) $ev['team']['id'] : null;
            $side = $tid !== null && $tid === $homeTeamId
                ? 'home'
                : ($tid !== null && $tid === $awayTeamId ? 'away' : 'neutral');

            $time = (string) ($ev['clock']['displayValue'] ?? '');
            $kind = (string) ($ev['type']['text'] ?? 'Event');
            $text = (string) ($ev['text'] ?? $ev['shortText'] ?? '');
            if ($text === '') {
                continue;
            }

            $out[] = [
                'time' => $time !== '' ? $time : '—',
                'side' => $side,
                'kind' => mb_strtoupper(mb_substr($kind, 0, 12)),
                'text' => $text,
            ];
            if (count($out) >= 16) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $rosters
     * @return array{home: list<array{name: string, jersey: string, position: string, starter: bool}>, away: list<array{name: string, jersey: string, position: string, starter: bool}>}
     */
    private function extractLineups(mixed $rosters, ?string $homeTeamId, ?string $awayTeamId): array
    {
        $out = ['home' => [], 'away' => []];
        if (! is_array($rosters)) {
            return $out;
        }

        foreach ($rosters as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $tid = isset($entry['team']['id']) ? (string) $entry['team']['id'] : null;
            $homeAway = $entry['homeAway'] ?? null;
            $side = $homeAway === 'home' || ($homeTeamId !== null && $tid === $homeTeamId)
                ? 'home'
                : ($homeAway === 'away' || ($awayTeamId !== null && $tid === $awayTeamId) ? 'away' : null);

            if ($side === null || ! is_array($entry['roster'] ?? null)) {
                continue;
            }

            foreach ($entry['roster'] as $player) {
                if (! is_array($player)) {
                    continue;
                }
                $name = (string) ($player['athlete']['displayName'] ?? $player['athlete']['shortName'] ?? '');
                if ($name === '') {
                    continue;
                }
                $out[$side][] = [
                    'name' => $name,
                    'jersey' => isset($player['jersey']) ? (string) $player['jersey'] : '',
                    'position' => (string) ($player['position']['abbreviation'] ?? ''),
                    'starter' => (bool) ($player['starter'] ?? false),
                ];
                if (count($out[$side]) >= 25) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Build a live "as it stands" table from stored league standings + active live matches in that league.
     *
     * @return array{season: ?string, league_name: ?string, rows: list<array<string, mixed>>}|null
     */
    private function buildLiveTable(SportsEvent $event): ?array
    {
        if ($event->sports_league_id === null) {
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

        $liveInLeague = SportsEvent::query()
            ->where('sports_league_id', $event->sports_league_id)
            ->where('is_live', true)
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->get();

        $winPts = $event->sport_slug === 'rugby' ? 4 : 3;
        $drawPts = $event->sport_slug === 'rugby' ? 2 : 1;

        $focusedHome = $this->norm($event->home_team);
        $focusedAway = $this->norm($event->away_team);

        $rows = [];
        foreach ($standingRows as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $team = (string) ($raw['strTeam'] ?? $raw['team'] ?? '');
            if ($team === '') {
                continue;
            }
            $rows[] = [
                'team' => $team,
                'team_norm' => $this->norm($team),
                'badge_url' => isset($raw['strBadge']) ? (string) $raw['strBadge'] : null,
                'old_rank' => (int) ($raw['intRank'] ?? 0),
                'played' => (int) ($raw['intPlayed'] ?? 0),
                'won' => (int) ($raw['intWin'] ?? 0),
                'drawn' => (int) ($raw['intDraw'] ?? 0),
                'lost' => (int) ($raw['intLoss'] ?? 0),
                'gf' => (int) ($raw['intGoalsFor'] ?? 0),
                'ga' => (int) ($raw['intGoalsAgainst'] ?? 0),
                'gd' => (int) ($raw['intGoalDifference'] ?? 0),
                'points' => (int) ($raw['intPoints'] ?? 0),
                'is_live' => false,
                'is_focused' => $this->teamsMatch($this->norm($team), $focusedHome)
                    || $this->teamsMatch($this->norm($team), $focusedAway),
                'live_score' => null,
                'live_clock' => null,
            ];
        }

        // Apply live match results in-memory to compute "as it stands".
        foreach ($liveInLeague as $match) {
            $hNorm = $this->norm($match->home_team);
            $aNorm = $this->norm($match->away_team);
            $hScore = (int) $match->home_score;
            $aScore = (int) $match->away_score;
            $scoreStr = "{$hScore}–{$aScore}";

            foreach ($rows as &$r) {
                $isHome = $this->teamsMatch($r['team_norm'], $hNorm);
                $isAway = ! $isHome && $this->teamsMatch($r['team_norm'], $aNorm);
                if (! $isHome && ! $isAway) {
                    continue;
                }

                $for = $isHome ? $hScore : $aScore;
                $against = $isHome ? $aScore : $hScore;
                $r['played']++;
                $r['gf'] += $for;
                $r['ga'] += $against;
                $r['gd'] = $r['gf'] - $r['ga'];
                if ($for > $against) {
                    $r['won']++;
                    $r['points'] += $winPts;
                } elseif ($for === $against) {
                    $r['drawn']++;
                    $r['points'] += $drawPts;
                } else {
                    $r['lost']++;
                }
                $r['is_live'] = true;
                $r['live_score'] = $scoreStr;
                $r['live_clock'] = $match->live_clock;
            }
            unset($r);
        }

        usort($rows, static function (array $a, array $b): int {
            return [$b['points'], $b['gd'], $b['gf']] <=> [$a['points'], $a['gd'], $a['gf']];
        });

        $final = [];
        foreach ($rows as $idx => $r) {
            $rank = $idx + 1;
            $oldRank = $r['old_rank'] > 0 ? $r['old_rank'] : $rank;
            unset($r['team_norm']);
            $final[] = array_merge($r, [
                'rank' => $rank,
                'rank_delta' => $oldRank - $rank,
            ]);
        }

        return [
            'season' => $season,
            'league_name' => $event->league_name ?? $event->league?->name,
            'rows' => $final,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPayload(SportsEvent $event, string $note): array
    {
        return [
            'available' => false,
            'clock' => $event->live_clock,
            'note' => $note,
            'venue' => $event->venue,
            'referee' => null,
            'attendance' => null,
            'stats' => [],
            'timeline' => [],
            'lineups' => ['home' => [], 'away' => []],
            'table' => $this->buildLiveTable($event),
        ];
    }

    private function norm(?string $name): string
    {
        if ($name === null) {
            return '';
        }

        $clean = strtolower($name);
        $clean = preg_replace('/\b(fc|afc|rfc|sc|cf|utd|united|rugby)\b/', '', $clean) ?? $clean;
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    private function teamsMatch(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }
}
