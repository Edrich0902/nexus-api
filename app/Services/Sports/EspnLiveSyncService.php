<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
use App\Models\Sports\SportsEvent;
use App\Models\Sports\SportsLeague;
use App\Models\Sports\SportsStanding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class EspnLiveSyncService
{
    private const FINISHED_STATUSES = [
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
    ) {}

    /**
     * @return array{active_events: int, leagues_polled: int, updated: int}
     */
    public function syncLive(): array
    {
        $now = now();
        $windowStart = $now->copy()->subHours(3);
        $windowEnd = $now->copy()->addMinutes(15);

        /** @var Collection<int, SportsEvent> $candidates */
        $candidates = SportsEvent::query()
            ->with('league')
            ->whereNotNull('home_team')
            ->whereNotNull('away_team')
            ->where(function ($q) use ($windowStart, $windowEnd) {
                $q->where('is_live', true)
                    ->orWhere(function ($inner) use ($windowStart, $windowEnd) {
                        $inner->whereBetween('starts_at', [$windowStart, $windowEnd]);
                    });
            })
            ->get()
            ->filter(fn (SportsEvent $event) => $event->is_live || ! $this->isFinished($event->status));

        if ($candidates->isEmpty()) {
            return ['active_events' => 0, 'leagues_polled' => 0, 'updated' => 0];
        }

        /** @var array<int|string, string> $espnPaths */
        $espnPaths = config('services.sportsdb.espn_paths', []);

        $byPath = [];
        foreach ($candidates as $event) {
            $sportsDbLeagueId = $event->league?->sportsdb_id;
            $path = $sportsDbLeagueId !== null ? ($espnPaths[$sportsDbLeagueId] ?? null) : null;
            if (! is_string($path) || $path === '') {
                continue;
            }
            $byPath[$path][] = $event;
        }

        $updated = 0;
        $matchedIds = [];

        foreach ($byPath as $path => $events) {
            $espnEvents = $this->espn->scoreboard($path);
            if ($espnEvents === []) {
                continue;
            }

            foreach ($events as $event) {
                $match = $this->matchEvent($event, $espnEvents);
                if ($match === null) {
                    continue;
                }

                $matchedIds[$event->id] = true;
                if ($this->applyMatch($event, $match)) {
                    $updated++;
                }
            }
        }

        // Reconcile stale live events that disappeared from ESPN scoreboards after 4h.
        $staleCutoff = $now->copy()->subHours(4);
        foreach ($candidates as $event) {
            if (
                $event->is_live
                && ! isset($matchedIds[$event->id])
                && $event->starts_at !== null
                && $event->starts_at->lt($staleCutoff)
            ) {
                $event->forceFill([
                    'is_live' => false,
                    'live_clock' => null,
                ])->save();
                $updated++;
            }
        }

        return [
            'active_events' => $candidates->count(),
            'leagues_polled' => count($byPath),
            'updated' => $updated,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $espnEvents
     * @return array<string, mixed>|null
     */
    private function matchEvent(SportsEvent $event, array $espnEvents): ?array
    {
        $homeNorm = $this->norm($event->home_team);
        $awayNorm = $this->norm($event->away_team);
        if ($homeNorm === '' || $awayNorm === '') {
            return null;
        }

        $eventDate = $event->event_date?->toDateString();

        foreach ($espnEvents as $raw) {
            $comp = $raw['competitions'][0] ?? null;
            if (! is_array($comp)) {
                continue;
            }

            if ($eventDate !== null && is_string($raw['date'] ?? null)) {
                try {
                    $espnDate = Carbon::parse($raw['date'])->toDateString();
                    if (abs(Carbon::parse($eventDate)->diffInDays(Carbon::parse($espnDate))) > 1) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Ignore bad date strings and fall back to name match.
                }
            }

            $competitors = $comp['competitors'] ?? [];
            if (! is_array($competitors) || count($competitors) < 2) {
                continue;
            }

            $home = null;
            $away = null;
            foreach ($competitors as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (($c['homeAway'] ?? null) === 'home') {
                    $home = $c;
                } elseif (($c['homeAway'] ?? null) === 'away') {
                    $away = $c;
                }
            }

            if ($home === null || $away === null) {
                continue;
            }

            $espnHome = $this->norm($home['team']['displayName'] ?? $home['team']['name'] ?? null);
            $espnAway = $this->norm($away['team']['displayName'] ?? $away['team']['name'] ?? null);

            if ($this->teamsMatch($homeNorm, $espnHome) && $this->teamsMatch($awayNorm, $espnAway)) {
                return [
                    'espn_event_id' => isset($raw['id']) ? (string) $raw['id'] : null,
                    'home_score' => $this->toInt($home['score'] ?? null),
                    'away_score' => $this->toInt($away['score'] ?? null),
                    'state' => (string) ($raw['status']['type']['state'] ?? ''),
                    'short_detail' => isset($raw['status']['type']['shortDetail'])
                        ? mb_substr((string) $raw['status']['type']['shortDetail'], 0, 32)
                        : null,
                ];
            }
        }

        return null;
    }

    /**
     * @param  array{espn_event_id?: ?string, home_score: ?int, away_score: ?int, state: string, short_detail: ?string}  $match
     */
    private function applyMatch(SportsEvent $event, array $match): bool
    {
        $isLive = $match['state'] === 'in';
        $isPost = $match['state'] === 'post';

        $updates = [
            'is_live' => $isLive,
            'live_clock' => $isLive ? $match['short_detail'] : ($isPost ? $match['short_detail'] : null),
        ];

        if (! empty($match['espn_event_id'])) {
            $raw = is_array($event->raw) ? $event->raw : [];
            if (($raw['espn_event_id'] ?? null) !== $match['espn_event_id']) {
                $raw['espn_event_id'] = $match['espn_event_id'];
                $updates['raw'] = $raw;
            }
        }

        if ($match['home_score'] !== null) {
            $updates['home_score'] = $match['home_score'];
        }
        if ($match['away_score'] !== null) {
            $updates['away_score'] = $match['away_score'];
        }
        if ($isLive) {
            $updates['status'] = 'In Progress';
        } elseif ($isPost) {
            $updates['status'] = 'Match Finished';
        }

        $changed = false;
        foreach ($updates as $k => $v) {
            if ($event->getAttribute($k) !== $v) {
                $changed = true;
                break;
            }
        }

        if (! $changed) {
            return false;
        }

        $event->forceFill($updates)->save();

        return true;
    }

    private function isFinished(?string $status): bool
    {
        if ($status === null || $status === '') {
            return false;
        }

        return in_array(strtolower(trim($status)), self::FINISHED_STATUSES, true);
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

    private function toInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Pull rugby standings from ESPN into sports_standings using the same row
     * shape as TheSportsDB football tables.
     */
    public function syncRugbyStandings(): int
    {
        /** @var array<int|string, string> $espnPaths */
        $espnPaths = config('services.sportsdb.espn_paths', []);
        $rugbyLeagues = SportsLeague::query()->where('sport_slug', 'rugby')->get();
        $synced = 0;

        foreach ($rugbyLeagues as $league) {
            $path = $espnPaths[$league->sportsdb_id] ?? null;
            if (! is_string($path) || ! str_starts_with($path, 'rugby/')) {
                continue;
            }

            $payload = $this->espn->standings($path);
            $entries = $payload['entries'];
            if ($entries === []) {
                continue;
            }

            $rows = [];
            foreach ($entries as $idx => $entry) {
                $team = $entry['team'] ?? [];
                $stats = [];
                foreach ($entry['stats'] ?? [] as $s) {
                    if (is_array($s) && is_string($s['name'] ?? null)) {
                        $stats[$s['name']] = $s['displayValue'] ?? $s['value'] ?? null;
                    }
                }
                $rawForm = isset($stats['overall']) ? (string) $stats['overall'] : '';
                $rows[] = [
                    'intRank' => (int) ($stats['rank'] ?? $idx + 1),
                    'strTeam' => (string) ($team['displayName'] ?? $team['name'] ?? 'Unknown'),
                    'strBadge' => $team['logos'][0]['href'] ?? null,
                    'intPlayed' => (string) ($stats['gamesPlayed'] ?? '0'),
                    'intGoalDifference' => (string) ($stats['pointsDifference'] ?? '0'),
                    'intPoints' => (string) ($stats['points'] ?? '0'),
                    'strForm' => preg_match('/^[WDL]+$/i', $rawForm) === 1 ? strtoupper($rawForm) : null,
                ];
            }

            usort($rows, fn (array $a, array $b) => $a['intRank'] <=> $b['intRank']);

            SportsStanding::query()->updateOrCreate(
                ['sports_league_id' => $league->id],
                [
                    'season' => $payload['season'] ?? (string) now()->year,
                    'rows' => $rows,
                    'synced_at' => now(),
                ],
            );
            $synced++;
        }

        return $synced;
    }
}
