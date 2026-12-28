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
    public function scoreboard(string $path): array
    {
        $url = self::BASE_URL.'/'.ltrim($path, '/').'/scoreboard';

        try {
            $response = Http::timeout(8)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; NexusHub/1.0)'])
                ->get($url);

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
            $entries = $data['children'][0]['standings']['entries']
                ?? $data['standings']['entries']
                ?? [];

            return [
                'season' => $season,
                'entries' => is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [],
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
}
