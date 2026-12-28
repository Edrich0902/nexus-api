<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use Illuminate\Support\Facades\Cache;

class SportsExternalStatsService
{
    public function __construct(
        private readonly EspnIntegration $espn,
    ) {}

    /**
     * Fetch normalized full standings from ESPN (cached 15 min).
     *
     * @return array{season: ?string, rows: list<array<string, mixed>>}
     */
    public function leagueStandings(string $path): array
    {
        $cacheKey = 'sports:espn:standings:'.md5($path);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ($cached['rows'] ?? []) !== []) {
            return $cached;
        }

        $payload = $this->espn->standings($path);
        $entries = $payload['entries'];
        if ($entries === []) {
            return ['season' => null, 'rows' => []];
        }

        $rows = [];
        foreach ($entries as $idx => $entry) {
            $team = is_array($entry['team'] ?? null) ? $entry['team'] : [];
            $stats = [];
            foreach ((array) ($entry['stats'] ?? []) as $s) {
                if (is_array($s) && is_string($s['name'] ?? null)) {
                    $stats[$s['name']] = $s['displayValue'] ?? $s['value'] ?? null;
                }
            }

            $rows[] = [
                'intRank' => (int) ($stats['rank'] ?? ($idx + 1)),
                'strTeam' => (string) ($team['displayName'] ?? $team['name'] ?? 'Unknown'),
                'strBadge' => $team['logos'][0]['href'] ?? null,
                'intPlayed' => (string) ($stats['gamesPlayed'] ?? '0'),
                'intWin' => (string) ($stats['wins'] ?? '0'),
                'intDraw' => (string) ($stats['ties'] ?? $stats['draws'] ?? '0'),
                'intLoss' => (string) ($stats['losses'] ?? '0'),
                'intGoalDifference' => (string) ($stats['pointDifferential'] ?? $stats['pointsDifference'] ?? '0'),
                'intPoints' => (string) ($stats['points'] ?? '0'),
                'strForm' => isset($stats['overall']) ? (string) $stats['overall'] : null,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['intRank'] <=> $b['intRank']);

        $result = [
            'season' => $payload['season'],
            'rows' => $rows,
        ];
        Cache::put($cacheKey, $result, 900);

        return $result;
    }

    /**
     * Merge ESPN standings (primary, full table) with TheSportsDB rows (enrichment & fallback).
     *
     * @param  list<array<string, mixed>>  $espnRows
     * @param  list<array<string, mixed>>  $sportsDbRows
     * @return list<array<string, mixed>>
     */
    public function mergeStandings(array $espnRows, array $sportsDbRows): array
    {
        if ($espnRows === []) {
            return $sportsDbRows;
        }
        if ($sportsDbRows === []) {
            return $espnRows;
        }

        $dbByName = [];
        foreach ($sportsDbRows as $r) {
            if (! is_array($r)) {
                continue;
            }
            $key = $this->normalizeTeamName((string) ($r['strTeam'] ?? $r['team'] ?? ''));
            if ($key !== '') {
                $dbByName[$key] = $r;
            }
        }

        $merged = [];
        foreach ($espnRows as $row) {
            $key = $this->normalizeTeamName((string) ($row['strTeam'] ?? ''));
            $db = $dbByName[$key] ?? null;
            if ($db !== null) {
                $row['strBadge'] = ($row['strBadge'] ?? null) ?: ($db['strBadge'] ?? $db['strTeamBadge'] ?? null);
                $row['strForm'] = ($row['strForm'] ?? null) ?: ($db['strForm'] ?? null);
                $row['strDescription'] = $row['strDescription'] ?? $db['strDescription'] ?? null;
                $row['idTeam'] = $db['idTeam'] ?? null;
                unset($dbByName[$key]);
            }
            $merged[] = $row;
        }

        return $merged;
    }

    /**
     * Fetch full ESPN team roster and augment with TheSportsDB player entries (or fall back to them).
     *
     * @param  list<array<string, mixed>>  $sportsDbRoster
     * @return list<array<string, mixed>>
     */
    public function augmentedRoster(string $espnPath, string $teamName, array $sportsDbRoster = []): array
    {
        $cacheKey = 'sports:espn:roster:'.md5($espnPath.'|'.mb_strtolower($teamName));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            $espnRoster = $cached;
        } else {
            $espnRoster = [];
            $teamId = $this->resolveEspnTeamId($espnPath, $teamName);
            if ($teamId !== null) {
                $raw = $this->espn->teamRoster($espnPath, $teamId);
                foreach ($raw as $p) {
                    $name = trim((string) ($p['displayName'] ?? $p['fullName'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $position = is_array($p['position'] ?? null)
                        ? (string) ($p['position']['displayName'] ?? $p['position']['name'] ?? $p['position']['abbreviation'] ?? '')
                        : '';
                    $nationality = is_array($p['citizenship'] ?? null)
                        ? (string) ($p['citizenship']['name'] ?? '')
                        : (is_string($p['citizenship'] ?? null) ? $p['citizenship'] : '');
                    $thumb = is_array($p['headshot'] ?? null) ? ($p['headshot']['href'] ?? null) : null;

                    $espnRoster[] = [
                        'id' => null,
                        'espn_id' => isset($p['id']) ? (string) $p['id'] : null,
                        'name' => $name,
                        'position' => $position,
                        'jersey' => (string) ($p['jersey'] ?? ''),
                        'nationality' => $nationality,
                        'thumb_url' => is_string($thumb) && $thumb !== '' ? $thumb : null,
                    ];
                }
            }
            if ($espnRoster !== []) {
                Cache::put($cacheKey, $espnRoster, 43200);
            }
        }

        if ($espnRoster === []) {
            return $sportsDbRoster;
        }
        if ($sportsDbRoster === []) {
            return $espnRoster;
        }

        $dbByName = [];
        foreach ($sportsDbRoster as $p) {
            $key = $this->normalizePersonName((string) ($p['name'] ?? ''));
            if ($key !== '') {
                $dbByName[$key] = $p;
            }
        }

        $merged = [];
        foreach ($espnRoster as $ep) {
            $key = $this->normalizePersonName((string) ($ep['name'] ?? ''));
            $db = $dbByName[$key] ?? null;
            if ($db !== null) {
                $ep['id'] = $db['id'] ?? $ep['id'];
                $ep['position'] = $ep['position'] !== '' ? $ep['position'] : (string) ($db['position'] ?? '');
                $ep['jersey'] = $ep['jersey'] !== '' ? $ep['jersey'] : (string) ($db['jersey'] ?? '');
                $ep['nationality'] = $ep['nationality'] !== '' ? $ep['nationality'] : (string) ($db['nationality'] ?? '');
                // Prefer SportsDB cutout when available, otherwise ESPN headshot.
                $ep['thumb_url'] = $db['thumb_url'] ?: $ep['thumb_url'];
                unset($dbByName[$key]);
            }
            $merged[] = $ep;
        }

        // Append any players present only in TheSportsDB.
        foreach ($dbByName as $leftover) {
            $merged[] = $leftover;
        }

        return $merged;
    }

    /**
     * Cached ESPN career/season athlete statistics grouped by category.
     *
     * @return list<array<string, mixed>>
     */
    public function athleteStats(string $sport, string $espnId): array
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
    public function golfLeaderboard(SportsEvent $event): array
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
    public function tennisSets(SportsEvent $event): array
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

    public function espnPathForLeague(?SportsLeague $league): ?string
    {
        $leagueId = $league?->sportsdb_id;
        if ($leagueId === null) {
            return null;
        }
        /** @var array<int|string, string> $map */
        $map = config('services.sportsdb.espn_paths', []);
        $path = $map[$leagueId] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    private function espnPathFor(SportsEvent $event): ?string
    {
        return $this->espnPathForLeague($event->league);
    }

    private function resolveEspnTeamId(string $espnPath, string $teamName): ?string
    {
        $cacheKey = 'sports:espn:teams:'.md5($espnPath);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            $teams = $cached;
        } else {
            $teams = $this->espn->leagueTeams($espnPath);
            if ($teams !== []) {
                Cache::put($cacheKey, $teams, 86400);
            }
        }

        $target = $this->normalizeTeamName($teamName);
        if ($target === '') {
            return null;
        }

        $partialId = null;
        foreach ($teams as $team) {
            $id = (string) ($team['id'] ?? '');
            if ($id === '' || ! ctype_digit($id)) {
                continue;
            }
            $candidates = [
                $this->normalizeTeamName((string) ($team['displayName'] ?? '')),
                $this->normalizeTeamName((string) ($team['name'] ?? '')),
                $this->normalizeTeamName((string) ($team['shortDisplayName'] ?? '')),
            ];
            if (in_array($target, $candidates, true)) {
                return $id;
            }
            foreach ($candidates as $cand) {
                if ($cand !== '' && $partialId === null && (str_contains($cand, $target) || str_contains($target, $cand))) {
                    $partialId = $id;
                }
            }
        }

        return $partialId;
    }

    private function normalizeTeamName(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = (string) preg_replace('/\b(fc|cf|afc|sc|ac|as|bv|sv|rb|club|deportivo|football club)\b/u', '', $s);

        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    private function normalizePersonName(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($name));
        $s = mb_strtolower($ascii !== false ? $ascii : trim($name));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }
}
