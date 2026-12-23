<?php

namespace App\Http\Controllers\Api\V1\Digest;

use App\Http\Controllers\Controller;
use App\Services\Digest\PeriodDigestService;
use App\Services\Digest\WeeklyDigestService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeeklyDigestController extends Controller
{
    public function __construct(
        private readonly WeeklyDigestService $digests,
        private readonly PeriodDigestService $periods,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->digests->index($request->user()));
    }

    public function periods(): JsonResponse
    {
        return response()->json($this->periods->periods());
    }

    public function showPeriod(Request $request, string $type, string $key): JsonResponse
    {
        if (! in_array($type, ['month', 'year'], true)) {
            return response()->json(['message' => 'Invalid period type.'], 422);
        }

        if ($type === 'month' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $key)) {
            return response()->json(['message' => 'Invalid month key.'], 422);
        }

        if ($type === 'year' && ! preg_match('/^\d{4}$/', $key)) {
            return response()->json(['message' => 'Invalid year key.'], 422);
        }

        return response()->json($this->periods->forPeriod($request->user(), $type, $key));
    }

    public function show(Request $request, string $weekStart): JsonResponse
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStart)) {
            return response()->json(['message' => 'Invalid week start date.'], 422);
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $weekStart);
        } catch (\Throwable) {
            return response()->json(['message' => 'Invalid week start date.'], 422);
        }

        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $weekStart) {
            return response()->json(['message' => 'Invalid week start date.'], 422);
        }

        $isCurrentWeek = $date->startOfWeek(CarbonImmutable::MONDAY)->equalTo(
            CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY)->startOfDay()
        );

        return response()->json(
            $this->digests->forWeek($request->user(), $date, refresh: $isCurrentWeek)
        );
    }
}
