<?php

namespace App\Http\Controllers\Api\V1\Digest;

use App\Http\Controllers\Controller;
use App\Services\Digest\WeeklyDigestService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeeklyDigestController extends Controller
{
    public function __construct(
        private readonly WeeklyDigestService $digests,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->digests->index($request->user()));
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
