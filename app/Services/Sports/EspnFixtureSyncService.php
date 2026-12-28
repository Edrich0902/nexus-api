<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use Illuminate\Support\Carbon;

class EspnFixtureSyncService
{
    /**
     * Deterministic high-range offset for ESPN-only events so sportsdb_id remains
     * unique, non-null, and never collides with real TheSportsDB event IDs.
     */
    private const SYNTHETIC_ID_BASE = 9_000_000_000_000;

    public function __construct(
        private readonly EspnIntegration $espn,
        private readonly SportsExternalStatsService $externalStats,
    ) {}

    /**
     * Pull past 14d + next 21d of events from ESPN for a mapped league and upsert
     * into sports_events, merging into existing TheSportsDB rows on date+matchup.
     */
    public function syncLeague(SportsLeague $league, ?Carbon $from = null, ?Carbon $to = null): int
    {
        $path = $this->externalStats->espnPathForLeague($league);
        if ($path === null) {
            return 0;
        }

        $start = $from ?? now()->subDays(14);
        $end = $to ?? now()->addDays(21);
        $events = $this->espn->scoreboardRange($path, $start, $end);
        if ($events === []) {
            return 0;
        }

        $saved = 0;
        foreach ($events as $raw) {
            if ($this->upsertEvent($league, $raw)) {
                $saved++;
            }
        }

        return $saved;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function upsertEvent(SportsLeague $league, array $raw): bool
    {
        $espnId = isset($raw['id']) ? (string) $raw['id'] : '';
        if ($espnId === '' || ! ctype_digit($espnId)) {
            return false;
        }

        $comp = is_array($raw['competitions'][0] ?? null) ? $raw['competitions'][0] : [];
        $competitors = is_array($comp['competitors'] ?? null) ? $comp['competitors'] : [];
        $startsAt = null;
        if (is_string($raw['date'] ?? null) && $raw['date'] !== '') {
            try {
                $startsAt = Carbon::parse($raw['date'])->utc();
            } catch (\Throwable) {
                $startsAt = null;
            }
        }
        $eventDate = $startsAt?->toDateString();
        if ($eventDate === null) {
            return false;
        }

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

        $isMatch = $home !== null && $away !== null;
        $homeTeam = $isMatch ? trim((string) ($home['team']['displayName'] ?? $home['team']['name'] ?? $home['athlete']['displayName'] ?? '')) : null;
        $awayTeam = $isMatch ? trim((string) ($away['team']['displayName'] ?? $away['team']['name'] ?? $away['athlete']['displayName'] ?? '')) : null;
        $name = trim((string) ($raw['name'] ?? ($isMatch ? "{$homeTeam} vs {$awayTeam}" : '')));
        if ($name === '') {
            return false;
        }

        $statusType = is_array($comp['status']['type'] ?? null) ? $comp['status']['type'] : [];
        $state = strtolower((string) ($statusType['state'] ?? 'pre'));
        $isLive = $state === 'in';
        $completed = (bool) ($statusType['completed'] ?? false) || $state === 'post';
        $statusText = (string) ($statusType['shortDetail'] ?? $statusType['description'] ?? ($completed ? 'Match Finished' : 'Not Started'));
        $clock = $isLive ? (string) ($comp['status']['displayClock'] ?? $statusType['shortDetail'] ?? 'LIVE') : null;

        $homeScore = ($isLive || $completed) && isset($home['score']) && is_numeric($home['score'])
            ? (int) $home['score']
            : null;
        $awayScore = ($isLive || $completed) && isset($away['score']) && is_numeric($away['score'])
            ? (int) $away['score']
            : null;

        $homeBadge = $home['team']['logos'][0]['href'] ?? ($home['team']['logo'] ?? null);
        $awayBadge = $away['team']['logos'][0]['href'] ?? ($away['team']['logo'] ?? null);
        $venue = is_array($comp['venue'] ?? null) ? ($comp['venue']['fullName'] ?? null) : null;
        $country = is_array($comp['venue']['address'] ?? null) ? ($comp['venue']['address']['country'] ?? null) : null;

        $syntheticId = self::SYNTHETIC_ID_BASE + (int) $espnId;
        $existing = $this->findExisting($league, $espnId, $syntheticId, $eventDate, $homeTeam, $awayTeam, $name);

        if ($existing !== null) {
            $rawData = is_array($existing->raw) ? $existing->raw : [];
            $rawData['espn_event_id'] = $espnId;

            $existing->forceFill([
                'starts_at' => $existing->starts_at ?? $startsAt,
                'status' => $isLive || $completed ? $statusText : ($existing->status ?: $statusText),
                'is_live' => $isLive,
                'live_clock' => $clock,
                'home_score' => $homeScore ?? $existing->home_score,
                'away_score' => $awayScore ?? $existing->away_score,
                'home_badge_url' => $existing->home_badge_url ?: (is_string($homeBadge) ? $homeBadge : null),
                'away_badge_url' => $existing->away_badge_url ?: (is_string($awayBadge) ? $awayBadge : null),
                'venue' => $existing->venue ?: (is_string($venue) ? $venue : null),
                'country' => $existing->country ?: (is_string($country) ? $country : null),
                'raw' => $rawData,
            ])->save();

            return true;
        }

        SportsEvent::query()->create([
            'sportsdb_id' => $syntheticId,
            'sports_league_id' => $league->id,
            'sport_slug' => $league->sport_slug,
            'name' => $name,
            'league_name' => $league->name,
            'event_date' => $eventDate,
            'event_time' => $startsAt?->format('H:i:s'),
            'starts_at' => $startsAt,
            'status' => $statusText,
            'is_live' => $isLive,
            'live_clock' => $clock,
            'home_team' => $homeTeam !== '' ? $homeTeam : null,
            'away_team' => $awayTeam !== '' ? $awayTeam : null,
            'home_badge_url' => is_string($homeBadge) ? $homeBadge : null,
            'away_badge_url' => is_string($awayBadge) ? $awayBadge : null,
            'league_badge_url' => $league->badge_url,
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'venue' => is_string($venue) ? $venue : null,
            'country' => is_string($country) ? $country : null,
            'is_major' => $this->isMajor($league->sport_slug, $name),
            'raw' => [
                'source' => 'espn',
                'espn_event_id' => $espnId,
            ],
        ]);

        return true;
    }

    private function findExisting(
        SportsLeague $league,
        string $espnId,
        int $syntheticId,
        string $eventDate,
        ?string $homeTeam,
        ?string $awayTeam,
        string $name,
    ): ?SportsEvent {
        $byId = SportsEvent::query()->where('sportsdb_id', $syntheticId)->first();
        if ($byId !== null) {
            return $byId;
        }

        $candidates = SportsEvent::query()
            ->where('sports_league_id', $league->id)
            ->whereDate('event_date', $eventDate)
            ->get();

        $hNorm = $this->norm($homeTeam);
        $aNorm = $this->norm($awayTeam);
        $nNorm = $this->norm($name);

        foreach ($candidates as $cand) {
            if (($cand->raw['espn_event_id'] ?? null) === $espnId) {
                return $cand;
            }
            if ($hNorm !== '' && $aNorm !== '') {
                $ch = $this->norm($cand->home_team);
                $ca = $this->norm($cand->away_team);
                if ($ch !== '' && $ca !== '' && $this->teamsMatch($ch, $hNorm) && $this->teamsMatch($ca, $aNorm)) {
                    return $cand;
                }
            } elseif ($nNorm !== '' && $this->norm($cand->name) === $nNorm) {
                return $cand;
            }
        }

        return null;
    }

    private function isMajor(string $sportSlug, string $name): bool
    {
        /** @var array<string, list<string>> $keywords */
        $keywords = config('services.sportsdb.major_keywords', []);
        foreach ($keywords[$sportSlug] ?? [] as $kw) {
            if (stripos($name, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    private function norm(?string $value): string
    {
        $s = mb_strtolower(trim((string) $value));
        $s = str_replace('&', ' and ', $s);
        $s = (string) preg_replace('/\b(and|fc|cf|afc|sc|ac|as|bv|sv|rb|club|deportivo|football club)\b/u', '', $s);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    private function teamsMatch(string $a, string $b): bool
    {
        return $a === $b || str_contains($a, $b) || str_contains($b, $a);
    }
}
