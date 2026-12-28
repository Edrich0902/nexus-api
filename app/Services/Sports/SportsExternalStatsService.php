<?php

namespace App\Services\Sports;

use App\Integrations\Espn\EspnIntegration;
use App\Models\Sports\SportsEvent;
use Illuminate\Support\Facades\Cache;

class SportsExternalStatsService
{
    public function __construct(
        private readonly EspnIntegration $espn,
    ) {}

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
}
