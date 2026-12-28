<?php

namespace App\Http\Controllers\Api\V1\Sports;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Sports\SportsEventResource;
use App\Models\Sports\SportsEvent;
use App\Services\Sports\MatchdayService;
use Illuminate\Http\JsonResponse;

class MatchdayController extends Controller
{
    public function __construct(
        private readonly MatchdayService $matchday,
    ) {}

    public function index(): JsonResponse
    {
        $data = $this->matchday->overview();

        return response()->json([
            'live' => SportsEventResource::collection($data['live']),
            'upcoming' => SportsEventResource::collection($data['upcoming']),
        ]);
    }

    public function stats(int $id): JsonResponse
    {
        $event = SportsEvent::query()->with('league')->findOrFail($id);

        return response()->json($this->matchday->eventStats($event));
    }
}
