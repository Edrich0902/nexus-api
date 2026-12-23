<?php

namespace App\Services\Spotify;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SpotifyMoodService
{
    /**
     * Weekly/monthly audio-feature averages with book & wine milestones.
     *
     * @return array<string, mixed>
     */
    public function timeline(User $user, string $range = '90d'): array
    {
        $now = CarbonImmutable::now()->endOfDay();
        $byMonth = $range === 'all';
        $start = match ($range) {
            '180d' => $now->subDays(180)->startOfDay(),
            '1y' => $now->subYear()->startOfDay(),
            'all' => null,
            default => $now->subDays(90)->startOfDay(),
        };

        $bucketExpr = $byMonth
            ? "DATE_FORMAT(srp.played_at, '%Y-%m')"
            : "DATE_FORMAT(DATE_SUB(DATE(srp.played_at), INTERVAL WEEKDAY(srp.played_at) DAY), '%Y-%m-%d')";

        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $bucketExpr = $byMonth
                ? "strftime('%Y-%m', srp.played_at)"
                : "date(srp.played_at, 'weekday 1', '-7 days')";
        }

        $query = DB::table('spotify_recently_played as srp')
            ->join('track_audio_features as taf', 'taf.spotify_track_id', '=', 'srp.spotify_track_id')
            ->where('srp.user_id', $user->id)
            ->whereNotNull('taf.energy')
            ->selectRaw("{$bucketExpr} as bucket")
            ->selectRaw('COUNT(*) as plays')
            ->selectRaw('AVG(taf.energy) as energy')
            ->selectRaw('AVG(taf.valence) as valence')
            ->selectRaw('AVG(taf.danceability) as danceability')
            ->selectRaw('AVG(taf.acousticness) as acousticness')
            ->selectRaw('AVG(taf.tempo) as tempo')
            ->groupByRaw($bucketExpr)
            ->orderByRaw($bucketExpr);

        if ($start !== null) {
            $query->where('srp.played_at', '>=', $start);
        }

        $rows = $query->get();

        $points = $rows->map(function ($r) use ($byMonth): array {
            $bucket = (string) $r->bucket;
            $label = $byMonth
                ? CarbonImmutable::createFromFormat('Y-m', $bucket)->format('M y')
                : CarbonImmutable::parse($bucket)->format('M j');

            return [
                'bucket' => $bucket,
                'label' => $label,
                'plays' => (int) $r->plays,
                'energy' => $r->energy !== null ? round((float) $r->energy, 3) : null,
                'valence' => $r->valence !== null ? round((float) $r->valence, 3) : null,
                'danceability' => $r->danceability !== null ? round((float) $r->danceability, 3) : null,
                'acousticness' => $r->acousticness !== null ? round((float) $r->acousticness, 3) : null,
                'tempo' => $r->tempo !== null ? round((float) $r->tempo, 1) : null,
            ];
        })->values()->all();

        $milestones = $this->milestones($user, $start, $byMonth);

        return [
            'range' => $range,
            'granularity' => $byMonth ? 'month' : 'week',
            'points' => $points,
            'milestones' => $milestones,
        ];
    }

    /**
     * @return list<array{bucket: string, kind: string, label: string, date: string}>
     */
    private function milestones(User $user, ?CarbonImmutable $start, bool $byMonth): array
    {
        $items = [];

        $books = DB::table('library_books')
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNotNull('finished_at');
        if ($start !== null) {
            $books->where('finished_at', '>=', $start->toDateString());
        }
        foreach ($books->orderByDesc('finished_at')->limit(12)->get(['title', 'finished_at']) as $b) {
            $d = CarbonImmutable::parse((string) $b->finished_at);
            $items[] = [
                'bucket' => $byMonth ? $d->format('Y-m') : $d->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                'kind' => 'book',
                'label' => 'Finished '.$b->title,
                'date' => $d->toDateString(),
            ];
        }

        $wines = DB::table('cellar_wine_tastings as t')
            ->join('cellar_wines as w', 'w.id', '=', 't.cellar_wine_id')
            ->where('t.user_id', $user->id);
        if ($start !== null) {
            $wines->where('t.tasted_on', '>=', $start->toDateString());
        }
        foreach ($wines->orderByDesc('t.tasted_on')->limit(12)->get(['w.name', 't.tasted_on']) as $w) {
            $d = CarbonImmutable::parse((string) $w->tasted_on);
            $items[] = [
                'bucket' => $byMonth ? $d->format('Y-m') : $d->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
                'kind' => 'wine',
                'label' => 'Tasted '.$w->name,
                'date' => $d->toDateString(),
            ];
        }

        usort($items, fn (array $a, array $b) => $b['date'] <=> $a['date']);

        return array_slice($items, 0, 12);
    }
}
