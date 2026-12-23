<?php

namespace App\Services\Goals;

use App\Models\Goals\PersonalGoal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class GoalProgressService
{
    /**
     * @return array{goals: list<array<string, mixed>>, listening_streak_days: int}
     */
    public function forUser(User $user): array
    {
        $goals = PersonalGoal::query()
            ->where('user_id', $user->id)
            ->orderByDesc('is_active')
            ->orderByDesc('year')
            ->orderBy('id')
            ->get();

        return [
            'goals' => $goals->map(fn (PersonalGoal $g) => $this->formatGoal($user, $g))->values()->all(),
            'listening_streak_days' => $this->listeningStreakDays($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatGoal(User $user, PersonalGoal $goal): array
    {
        [$start, $end] = $this->rangeFor($goal);
        $current = $this->metricValue($user, $goal->metric, $start, $end);
        $target = max(1, (int) $goal->target);
        $percent = min(100, (int) round(($current / $target) * 100));

        return [
            'id' => $goal->id,
            'title' => $goal->title,
            'metric' => $goal->metric,
            'period' => $goal->period,
            'target' => $target,
            'current' => $current,
            'percent' => $percent,
            'completed' => $current >= $target,
            'year' => $goal->year,
            'month' => $goal->month,
            'is_active' => $goal->is_active,
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function rangeFor(PersonalGoal $goal): array
    {
        if ($goal->period === 'month' && $goal->month !== null) {
            $start = CarbonImmutable::create($goal->year, $goal->month, 1)->startOfMonth();

            return [$start, $start->endOfMonth()];
        }

        $start = CarbonImmutable::create($goal->year, 1, 1)->startOfYear();

        return [$start, $start->endOfYear()];
    }

    private function metricValue(User $user, string $metric, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        return match ($metric) {
            'books_finished' => (int) DB::table('library_books')
                ->where('user_id', $user->id)
                ->whereNull('deleted_at')
                ->whereBetween('finished_at', [$startDate, $endDate])
                ->count(),
            'wines_tasted' => (int) DB::table('cellar_wine_tastings')
                ->where('user_id', $user->id)
                ->whereBetween('tasted_on', [$startDate, $endDate])
                ->count(),
            'beers_logged' => (int) DB::table('beer_beers')
                ->where('user_id', $user->id)
                ->whereNull('deleted_at')
                ->whereBetween('created_at', [$start, $end])
                ->count(),
            'spirits_logged' => (int) DB::table('spirit_spirits')
                ->where('user_id', $user->id)
                ->whereNull('deleted_at')
                ->whereBetween('created_at', [$start, $end])
                ->count(),
            'recipes_cooked' => (int) DB::table('kitchen_recipes')
                ->where('user_id', $user->id)
                ->whereNull('deleted_at')
                ->whereBetween('last_cooked_on', [$startDate, $endDate])
                ->count(),
            'listening_hours' => (int) floor(((int) DB::table('spotify_recently_played')
                ->join('spotify_tracks', 'spotify_tracks.id', '=', 'spotify_recently_played.spotify_track_id')
                ->where('spotify_recently_played.user_id', $user->id)
                ->whereBetween('spotify_recently_played.played_at', [$start, $end])
                ->sum('spotify_tracks.duration_ms')) / 3600000),
            'active_repos' => (int) DB::table('github_repos')
                ->where('user_id', $user->id)
                ->whereBetween('pushed_at', [$start, $end])
                ->count(),
            default => 0,
        };
    }

    private function listeningStreakDays(User $user): int
    {
        $days = DB::table('spotify_recently_played')
            ->selectRaw('DISTINCT DATE(played_at) as d')
            ->where('user_id', $user->id)
            ->where('played_at', '>=', now()->subDays(90))
            ->orderByDesc('d')
            ->pluck('d')
            ->map(fn ($d) => (string) $d)
            ->all();

        if ($days === []) {
            return 0;
        }

        $today = CarbonImmutable::today();
        $first = CarbonImmutable::parse($days[0]);
        if ($first->diffInDays($today) > 1) {
            return 0;
        }

        $streak = 0;
        $expected = $first;
        foreach ($days as $day) {
            if ($day !== $expected->toDateString()) {
                break;
            }
            $streak++;
            $expected = $expected->subDay();
        }

        return $streak;
    }
}
