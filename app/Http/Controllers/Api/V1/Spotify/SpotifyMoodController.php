<?php

namespace App\Http\Controllers\Api\V1\Spotify;

use App\Http\Controllers\Controller;
use App\Services\Spotify\SpotifyMoodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpotifyMoodController extends Controller
{
    public function __construct(
        private readonly SpotifyMoodService $mood,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $range = (string) $request->query('range', '90d');
        if (! in_array($range, ['90d', '180d', '1y', 'all'], true)) {
            $range = '90d';
        }

        return response()->json($this->mood->timeline($request->user(), $range));
    }
}
