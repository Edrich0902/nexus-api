<?php

namespace App\Services\Digest;

use App\Models\Digest\PeriodDigest;
use App\Models\User;
use Carbon\CarbonImmutable;

class PeriodDigestService
{
    public function __construct(
        private readonly WeeklyDigestService $weekly,
    ) {}

    /**
     * @return array{months: list<array{key: string, label: string}>, years: list<array{key: string, label: string}>}
     */
    public function periods(): array
    {
        $now = CarbonImmutable::now();
        $months = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $now->subMonths($i);
            $months[] = ['key' => $m->format('Y-m'), 'label' => $m->format('M Y')];
        }

        $years = [];
        for ($i = 0; $i < 3; $i++) {
            $y = $now->subYears($i);
            $years[] = ['key' => $y->format('Y'), 'label' => $y->format('Y')];
        }

        return ['months' => $months, 'years' => $years];
    }

    /**
     * @return array<string, mixed>
     */
    public function forPeriod(User $user, string $type, string $key): array
    {
        [$start, $end, $label, $isCurrent] = $this->bounds($type, $key);

        if (! $isCurrent) {
            $existing = PeriodDigest::query()
                ->where('user_id', $user->id)
                ->where('period_type', $type)
                ->where('period_key', $key)
                ->first();

            if ($existing instanceof PeriodDigest) {
                return $this->format($existing, $label);
            }
        }

        $summary = $this->weekly->buildSummary($user, $start, $end);
        $mins = (int) ($summary['listening']['minutes'] ?? 0);
        $hours = (int) round($mins / 60);
        $headline = $type === 'year'
            ? ($hours > 0 ? "{$hours} hours across {$key}." : "Your {$key} in review.")
            : ($hours > 0 ? "{$hours} hours in {$label}." : "{$label} in review.");

        $digest = PeriodDigest::query()->updateOrCreate(
            ['user_id' => $user->id, 'period_type' => $type, 'period_key' => $key],
            ['headline' => $headline, 'summary' => $summary, 'generated_at' => now()],
        );

        return $this->format($digest, $label);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string, 3: bool}
     */
    private function bounds(string $type, string $key): array
    {
        $now = CarbonImmutable::now();

        if ($type === 'year') {
            $start = CarbonImmutable::create((int) $key, 1, 1)->startOfYear();

            return [$start, $start->endOfYear(), $start->format('Y'), $start->year === $now->year];
        }

        $start = CarbonImmutable::createFromFormat('Y-m', $key)->startOfMonth();

        return [$start, $start->endOfMonth(), $start->format('F Y'), $start->format('Y-m') === $now->format('Y-m')];
    }

    /**
     * @return array<string, mixed>
     */
    private function format(PeriodDigest $digest, string $label): array
    {
        return [
            'period_type' => $digest->period_type,
            'period_key' => $digest->period_key,
            'label' => $label,
            'headline' => $digest->headline,
            'summary' => $digest->summary,
            'generated_at' => $digest->generated_at?->toIso8601String(),
        ];
    }
}
