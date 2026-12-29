<?php

namespace App\Http\Controllers\Api\V1\Sports;

use App\Http\Controllers\Controller;
use App\Services\Sports\SportsHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SportsHubController extends Controller
{
    public function __construct(
        private readonly SportsHubService $hub,
    ) {}

    public function eventDetail(int $id): JsonResponse
    {
        return response()->json(['data' => $this->hub->eventDetail($id)]);
    }

    public function leagueDetail(int $id): JsonResponse
    {
        return response()->json(['data' => $this->hub->leagueDetail($id)]);
    }

    public function teamDetail(Request $request, string $slug): JsonResponse
    {
        $sport = $request->query('sport');
        $sportHint = is_string($sport) && trim($sport) !== '' ? trim($sport) : null;

        return response()->json(['data' => $this->hub->teamDetail($slug, $sportHint)]);
    }

    public function search(Request $request): JsonResponse
    {
        $q = (string) $request->query('q', '');

        return response()->json(['data' => $this->hub->search($q)]);
    }

    public function followingFeed(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->hub->followingFeed((int) $request->user()->id)]);
    }
}
