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
}
