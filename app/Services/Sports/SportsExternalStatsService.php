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

            $rawForm = isset($stats['overall']) ? (string) $stats['overall'] : '';
            $rows[] = [
                'intRank' => (int) ($stats['rank'] ?? ($idx + 1)),
                'strTeam' => (string) ($team['displayName'] ?? $team['name'] ?? 'Unknown'),
                'strBadge' => $team['logos'][0]['href'] ?? null,
                'strGroup' => is_string($entry['_group'] ?? null) ? $entry['_group'] : null,
                'intPlayed' => (string) ($stats['gamesPlayed'] ?? '0'),
                'intWin' => (string) ($stats['wins'] ?? '0'),
                'intDraw' => (string) ($stats['ties'] ?? $stats['draws'] ?? '0'),
                'intLoss' => (string) ($stats['losses'] ?? '0'),
                'intGoalDifference' => (string) ($stats['pointDifferential'] ?? $stats['pointsDifference'] ?? '0'),
                'intPoints' => (string) ($stats['points'] ?? '0'),
                // ESPN 'overall' is a W-D-L record string (e.g. "9-2-1"), not W/D/L form chars.
                'strForm' => preg_match('/^[WDL]+$/i', $rawForm) === 1 ? strtoupper($rawForm) : null,
            ];
        }

        usort($rows, function (array $a, array $b): int {
            $gCmp = strcmp((string) ($a['strGroup'] ?? ''), (string) ($b['strGroup'] ?? ''));

            return $gCmp !== 0 ? $gCmp : ($a['intRank'] <=> $b['intRank']);
        });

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
                if ($raw === []) {
                    $raw = $this->espn->coreTeamRoster($espnPath, $teamId);
                }
                foreach ($raw as $p) {
                    $name = trim((string) ($p['displayName'] ?? $p['fullName'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $position = is_array($p['position'] ?? null)
                        ? ucfirst((string) ($p['position']['displayName'] ?? $p['position']['name'] ?? $p['position']['abbreviation'] ?? ''))
                        : '';
                    $nationality = is_array($p['citizenship'] ?? null)
                        ? (string) ($p['citizenship']['name'] ?? '')
                        : (is_string($p['citizenship'] ?? null) ? $p['citizenship'] : '');
                    if ($nationality === '' && is_array($p['birthPlace'] ?? null)) {
                        $nationality = (string) ($p['birthPlace']['country'] ?? '');
                    }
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
     * Fetch ESPN team schedule split into upcoming fixtures and recent results (cached 15 min).
     *
     * @return array{upcoming: list<array<string, mixed>>, results: list<array<string, mixed>>}
     */
    public function teamSchedule(string $espnPath, string $teamName, string $sportSlug, ?string $leagueName = null): array
    {
        $cacheKey = 'sports:espn:schedule:v3:'.md5($espnPath.'|'.mb_strtolower($teamName));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && (($cached['upcoming'] ?? []) !== [] || ($cached['results'] ?? []) !== [])) {
            return $cached;
        }

        $teamId = $this->resolveEspnTeamId($espnPath, $teamName);
        if ($teamId === null) {
            return ['upcoming' => [], 'results' => []];
        }

        $events = $this->espn->teamSchedule($espnPath, $teamId);
        if ($events === []) {
            return ['upcoming' => [], 'results' => []];
        }

        $upcoming = [];
        $results = [];
        $now = now();

        foreach ($events as $ev) {
            $comp = is_array($ev['competitions'][0] ?? null) ? $ev['competitions'][0] : [];
            $competitors = is_array($comp['competitors'] ?? null) ? $comp['competitors'] : [];
            $home = null;
            $away = null;
            foreach ($competitors as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (($c['homeAway'] ?? '') === 'home') {
                    $home = $c;
                } elseif (($c['homeAway'] ?? '') === 'away') {
                    $away = $c;
                }
            }
            if ($home === null || $away === null) {
                continue;
            }

            $startsAt = is_string($ev['date'] ?? null) ? $ev['date'] : null;
            $statusType = is_array($comp['status']['type'] ?? null) ? $comp['status']['type'] : [];
            $completed = (bool) ($statusType['completed'] ?? false);
            $rawHomeScore = is_array($home['score'] ?? null) ? ($home['score']['value'] ?? null) : ($home['score'] ?? null);
            $rawAwayScore = is_array($away['score'] ?? null) ? ($away['score']['value'] ?? null) : ($away['score'] ?? null);
            $homeScore = $completed && is_numeric($rawHomeScore) ? (int) $rawHomeScore : null;
            $awayScore = $completed && is_numeric($rawAwayScore) ? (int) $rawAwayScore : null;
            $homeName = (string) ($home['team']['displayName'] ?? $home['team']['name'] ?? '');
            $awayName = (string) ($away['team']['displayName'] ?? $away['team']['name'] ?? '');
            $homeBadge = $home['team']['logos'][0]['href'] ?? ($home['team']['logo'] ?? null);
            $awayBadge = $away['team']['logos'][0]['href'] ?? ($away['team']['logo'] ?? null);
            $item = [
                'id' => 0,
                'sportsdb_id' => 0,
                'sports_league_id' => null,
                'sport_slug' => $sportSlug,
                'name' => (string) ($ev['name'] ?? "{$homeName} vs {$awayName}"),
                'league_name' => (is_array($ev['league'] ?? null) ? ($ev['league']['name'] ?? $ev['league']['shortName'] ?? null) : null)
                    ?? $leagueName
                    ?? ($ev['season']['displayName'] ?? null),
                'league_badge_url' => null,
                'starts_at' => $startsAt,
                'event_date' => $startsAt !== null ? substr($startsAt, 0, 10) : null,
                'home_team' => $homeName,
                'away_team' => $awayName,
                'home_badge_url' => is_string($homeBadge) ? $homeBadge : null,
                'away_badge_url' => is_string($awayBadge) ? $awayBadge : null,
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'is_live' => false,
                'live_clock' => null,
                'status' => (string) ($statusType['shortDetail'] ?? $statusType['description'] ?? ''),
                'venue' => is_array($comp['venue'] ?? null) ? ($comp['venue']['fullName'] ?? null) : null,
                'country' => null,
            ];

            if ($completed || ($startsAt !== null && strtotime($startsAt) !== false && strtotime($startsAt) < $now->copy()->subHours(2)->getTimestamp())) {
                $results[] = $item;
            } else {
                $upcoming[] = $item;
            }
        }

        usort($upcoming, fn (array $a, array $b): int => strcmp((string) ($a['starts_at'] ?? ''), (string) ($b['starts_at'] ?? '')));
        usort($results, fn (array $a, array $b): int => strcmp((string) ($b['starts_at'] ?? ''), (string) ($a['starts_at'] ?? '')));

        $result = [
            'upcoming' => array_slice($upcoming, 0, 20),
            'results' => array_slice($results, 0, 20),
        ];
        if ($result['upcoming'] !== [] || $result['results'] !== []) {
            Cache::put($cacheKey, $result, 900);
        }

        return $result;
    }

    /**
     * Cached ESPN career/season athlete statistics grouped by category.
     *
     * @return list<array<string, mixed>>
     */
    public function athleteStats(string $sport, string $espnId): array
    {
        return Cache::remember("sports:athlete:stats:v2:{$sport}:{$espnId}", 21600, function () use ($sport, $espnId): array {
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
                $rawLabels = array_values(array_map('strval', (array) ($cat['labels'] ?? [])));
                $displayNames = array_values(array_map('strval', (array) ($cat['displayNames'] ?? [])));
                $labels = (count($displayNames) === count($rawLabels) && $displayNames !== [])
                    ? array_map(fn (string $d, string $r): string => $d !== '' ? $d : $this->humanStatLabel($r), $displayNames, $rawLabels)
                    : array_map(fn (string $r): string => $this->humanStatLabel($r), $rawLabels);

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

    private function humanStatLabel(string $code): string
    {
        return match (strtoupper(trim($code))) {
            'STRT' => 'Starts',
            'APP', 'GP' => 'Apps',
            'MIN' => 'Minutes',
            'FC' => 'Fouls',
            'FA' => 'Fouled',
            'YC' => 'Yellow Cards',
            'RC' => 'Red Cards',
            'G' => 'Goals',
            'A' => 'Assists',
            'SHOT', 'SH' => 'Shots',
            'SOG', 'ST' => 'On Target',
            'OFF', 'OF' => 'Offsides',
            'SV' => 'Saves',
            'GA' => 'Goals Against',
            'CS' => 'Clean Sheets',
            default => $code,
        };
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

    /**
     * Fetch normalized ESPN news articles (cached 30 min, fail-soft).
     *
     * @return list<array{headline: string, description: ?string, url: ?string, image_url: ?string, published_at: ?string, source: string}>
     */
    public function news(string $espnPath, int $limit = 8): array
    {
        $cacheKey = 'sports:espn:news:'.md5($espnPath).':'.$limit;

        return Cache::remember($cacheKey, 1800, function () use ($espnPath, $limit): array {
            $articles = $this->espn->news($espnPath, $limit);
            $out = [];
            foreach ($articles as $a) {
                $headline = trim((string) ($a['headline'] ?? ''));
                if ($headline === '') {
                    continue;
                }
                $images = is_array($a['images'] ?? null) ? $a['images'] : [];
                $img = isset($images[0]['url']) && is_string($images[0]['url']) ? $images[0]['url'] : null;
                $link = is_string($a['links']['web']['href'] ?? null) ? $a['links']['web']['href'] : null;
                $desc = is_string($a['description'] ?? null) && trim($a['description']) !== '' ? trim($a['description']) : null;
                $published = is_string($a['published'] ?? null) ? $a['published'] : null;

                $out[] = [
                    'headline' => $headline,
                    'description' => $desc,
                    'url' => $link,
                    'image_url' => $img,
                    'published_at' => $published,
                    'source' => 'ESPN',
                ];
            }

            return $out;
        });
    }

    private function normalizePersonName(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($name));
        $s = mb_strtolower($ascii !== false ? $ascii : trim($name));

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }
}
