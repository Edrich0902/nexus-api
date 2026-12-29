<?php

namespace App\Integrations\Espn;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Keyless ESPN public scoreboard JSON client for live score updates.
 * Fail-soft: returns an empty array on timeouts, rate limits, or HTTP errors.
 */
class EspnIntegration
{
    private const BASE_URL = 'https://site.api.espn.com/apis/site/v2/sports';

    /**
     * @return list<array<string, mixed>>
     */
    public function scoreboard(string $path, ?string $dates = null): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/scoreboard';

        try {
            $query = $dates !== null && $dates !== '' ? ['dates' => $dates] : [];
            $response = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url, $query);

            if (! $response->successful()) {
                return [];
            }

            $events = $response->json('events');
            if (! is_array($events)) {
                return [];
            }

            return array_values(array_filter($events, 'is_array'));
        } catch (\Throwable $e) {
            Log::debug('ESPN scoreboard request failed', ['path' => $path, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Fetch ESPN scoreboard events across a date range by fanning out single-date
     * ?dates=YYYYMMDD requests concurrently (ESPN rejects YYYYMMDD-YYYYMMDD on soccer).
     *
     * @return list<array<string, mixed>>
     */
    public function scoreboardRange(string $path, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/scoreboard';
        $dates = [];
        $cursor = \Illuminate\Support\Carbon::instance($from)->startOfDay();
        $end = \Illuminate\Support\Carbon::instance($to)->startOfDay();

        // Cap at 45 days to stay polite and bounded inside queue workers.
        while ($cursor->lte($end) && count($dates) < 45) {
            $dates[] = $cursor->format('Ymd');
            $cursor->addDay();
        }

        if ($dates === []) {
            return [];
        }

        try {
            $responses = Http::pool(fn ($pool) => array_map(
                fn (string $date) => $pool->timeout(8)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                    ->get($url, ['dates' => $date]),
                $dates,
            ));

            $byId = [];
            foreach ($responses as $res) {
                if (! $res instanceof \Illuminate\Http\Client\Response || ! $res->successful()) {
                    continue;
                }
                $events = $res->json('events');
                if (! is_array($events)) {
                    continue;
                }
                foreach ($events as $ev) {
                    if (! is_array($ev)) {
                        continue;
                    }
                    $key = isset($ev['id']) ? (string) $ev['id'] : md5((string) json_encode($ev));
                    $byId[$key] = $ev;
                }
            }

            return array_values($byId);
        } catch (\Throwable $e) {
            Log::debug('ESPN scoreboard range pool failed', ['path' => $path, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * @return array{season: ?string, entries: list<array<string, mixed>>}
     */
    public function standings(string $path): array
    {
        $url = 'https://site.api.espn.com/apis/v2/sports/'.ltrim($path, '/').'/standings';

        try {
            $response = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url);

            if (! $response->successful()) {
                return ['season' => null, 'entries' => []];
            }

            $data = $response->json();
            $season = is_string($data['season']['displayName'] ?? null)
                ? $data['season']['displayName']
                : (is_string($data['children'][0]['season']['displayName'] ?? null)
                    ? $data['children'][0]['season']['displayName']
                    : null);
            $entries = [];
            $children = is_array($data['children'] ?? null) ? $data['children'] : [];
            if ($children !== []) {
                $multiGroup = count($children) > 1;
                foreach ($children as $child) {
                    if (! is_array($child)) {
                        continue;
                    }
                    $groupName = $multiGroup && is_string($child['name'] ?? null) ? $child['name'] : null;
                    foreach ((array) ($child['standings']['entries'] ?? []) as $entry) {
                        if (! is_array($entry)) {
                            continue;
                        }
                        if ($groupName !== null) {
                            $entry['_group'] = $groupName;
                        }
                        $entries[] = $entry;
                    }
                }
            } else {
                foreach ((array) ($data['standings']['entries'] ?? []) as $entry) {
                    if (is_array($entry)) {
                        $entries[] = $entry;
                    }
                }
            }

            return [
                'season' => $season,
                'entries' => $entries,
            ];
        } catch (\Throwable $e) {
            Log::debug('ESPN standings request failed', ['path' => $path, 'error' => $e->getMessage()]);

            return ['season' => null, 'entries' => []];
        }
    }

    /**
     * Keyless ESPN match summary JSON (boxscore stats, key events, gameInfo).
     *
     * @return array<string, mixed>
     */
    public function summary(string $path, string $eventId): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/summary';

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url, ['event' => $eventId]);

            if (! $response->successful()) {
                return [];
            }

            $data = $response->json();

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            Log::debug('ESPN summary request failed', ['path' => $path, 'event' => $eventId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keyless ESPN league team list for resolving ESPN team IDs.
     *
     * @return list<array<string, mixed>>
     */
    public function leagueTeams(string $path): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/teams';

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url, ['limit' => 200]);

            if (! $response->successful()) {
                return [];
            }

            $teams = $response->json('sports.0.leagues.0.teams');
            if (! is_array($teams)) {
                return [];
            }

            $out = [];
            foreach ($teams as $entry) {
                $team = is_array($entry['team'] ?? null) ? $entry['team'] : $entry;
                if (is_array($team) && isset($team['id'])) {
                    $out[] = $team;
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Log::debug('ESPN league teams request failed', ['path' => $path, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keyless ESPN full team roster JSON.
     *
     * @return list<array<string, mixed>>
     */
    public function teamRoster(string $path, string $teamId): array
    {
        if (! ctype_digit($teamId)) {
            return [];
        }

        $url = self::BASE_URL.'/'.ltrim($path, '/')."/teams/{$teamId}/roster";

        try {
            $response = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url);

            if (! $response->successful()) {
                return [];
            }

            $athletes = $response->json('athletes');
            if (! is_array($athletes)) {
                return [];
            }

            $out = [];
            foreach ($athletes as $item) {
                if (! is_array($item)) {
                    continue;
                }
                // Soccer returns flat athlete objects; rugby/others group by position with 'items'.
                if (isset($item['items']) && is_array($item['items'])) {
                    foreach ($item['items'] as $sub) {
                        if (is_array($sub)) {
                            $out[] = $sub;
                        }
                    }
                } else {
                    $out[] = $item;
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Log::debug('ESPN team roster request failed', ['path' => $path, 'team' => $teamId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keyless ESPN Core API team athletes fallback (used for rugby, where site roster returns []).
     *
     * @return list<array<string, mixed>>
     */
    public function coreTeamRoster(string $path, string $teamId): array
    {
        if (! ctype_digit($teamId)) {
            return [];
        }

        $parts = explode('/', ltrim($path, '/'), 2);
        if (count($parts) !== 2) {
            return [];
        }
        [$sport, $league] = $parts;
        $years = [now()->year, now()->year - 1];

        $refs = [];
        foreach ($years as $year) {
            $url = 'https://sports.core.api.espn.com/v2/sports/'.rawurlencode($sport).'/leagues/'.rawurlencode($league)."/seasons/{$year}/teams/{$teamId}/athletes";
            try {
                $response = Http::timeout(8)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                    ->get($url, ['limit' => 60]);

                if (! $response->successful()) {
                    continue;
                }

                $items = $response->json('items');
                if (! is_array($items) || $items === []) {
                    continue;
                }

                foreach (array_slice($items, 0, 50) as $item) {
                    $ref = is_array($item) ? ($item['$ref'] ?? null) : null;
                    if (! is_string($ref) || $ref === '') {
                        continue;
                    }
                    $https = preg_replace('/^http:\/\//i', 'https://', $ref) ?? $ref;
                    if (parse_url($https, PHP_URL_HOST) === 'sports.core.api.espn.com') {
                        $refs[] = $https;
                    }
                }
                if ($refs !== []) {
                    break;
                }
            } catch (\Throwable $e) {
                Log::debug('ESPN core team roster index failed', ['path' => $path, 'team' => $teamId, 'year' => $year, 'error' => $e->getMessage()]);
            }
        }

        if ($refs === []) {
            return [];
        }

        try {
            $responses = Http::pool(fn ($pool) => array_map(
                fn (string $url) => $pool->timeout(8)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                    ->get($url),
                $refs,
            ));

            $out = [];
            foreach ($responses as $res) {
                if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                    $data = $res->json();
                    if (is_array($data)) {
                        $out[] = $data;
                    }
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Log::debug('ESPN core team roster pool failed', ['path' => $path, 'team' => $teamId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keyless ESPN team schedule (past results + upcoming fixtures).
     *
     * @return list<array<string, mixed>>
     */
    public function teamSchedule(string $path, string $teamId): array
    {
        $cleanPath = ltrim($path, '/');
        if (! ctype_digit($teamId) || str_starts_with($cleanPath, 'rugby/')) {
            return [];
        }

        // ESPN soccer/all returns fixtures & results across every competition (CL, cups, league).
        $effectivePath = str_starts_with($cleanPath, 'soccer/') ? 'soccer/all' : $cleanPath;
        $url = self::BASE_URL.'/'.$effectivePath."/teams/{$teamId}/schedule";
        $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'];

        // ESPN returns completed results by default and upcoming fixtures under ?fixture=true.
        $byId = [];
        foreach ([[], ['fixture' => 'true']] as $query) {
            try {
                $response = Http::timeout(8)
                    ->withHeaders($headers)
                    ->get($url, $query);

                if (! $response->successful()) {
                    continue;
                }

                $events = $response->json('events');
                if (! is_array($events)) {
                    continue;
                }

                foreach ($events as $ev) {
                    if (! is_array($ev)) {
                        continue;
                    }
                    $key = isset($ev['id']) ? (string) $ev['id'] : md5((string) json_encode($ev));
                    $byId[$key] = $ev;
                }
            } catch (\Throwable $e) {
                Log::debug('ESPN team schedule request failed', ['path' => $path, 'team' => $teamId, 'query' => $query, 'error' => $e->getMessage()]);
            }
        }

        return array_values($byId);
    }

    /**
     * Keyless ESPN athlete career/season stats JSON.
     *
     * @return array<string, mixed>
     */
    public function athleteStats(string $sport, string $athleteId): array
    {
        if (! ctype_digit($athleteId)) {
            return [];
        }

        $espnSport = match (strtolower($sport)) {
            'football', 'soccer' => 'soccer',
            'rugby', 'rugby union' => 'rugby',
            'golf' => 'golf',
            'tennis' => 'tennis',
            default => strtolower($sport),
        };

        $url = 'https://site.web.api.espn.com/apis/common/v3/sports/'.rawurlencode($espnSport)."/athletes/{$athleteId}/stats";

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url);

            if (! $response->successful()) {
                return [];
            }

            $data = $response->json();

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            Log::debug('ESPN athlete stats request failed', ['sport' => $sport, 'athlete' => $athleteId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keyless ESPN league/sport news feed JSON.
     *
     * @return list<array<string, mixed>>
     */
    public function news(string $path, int $limit = 8): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/news';

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url, ['limit' => max(1, min(20, $limit))]);

            if (! $response->successful()) {
                return [];
            }

            $articles = $response->json('articles');
            if (! is_array($articles)) {
                return [];
            }

            return array_values(array_filter($articles, 'is_array'));
        } catch (\Throwable $e) {
            Log::debug('ESPN news request failed', ['path' => $path, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
