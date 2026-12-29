<?php

namespace App\Http\Controllers\Api\V1\Sports;

use App\Http\Controllers\Controller;
use App\Models\Sports\SportsFavorite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SportsFavoriteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SportsFavorite::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('kind')
            ->orderBy('name');

        if ($sport = $request->string('sport')->toString()) {
            $query->where('sport_slug', $sport);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:team,league'],
            'sport_slug' => ['required', 'string', 'in:football,tennis,rugby,golf,darts,field-hockey,cricket'],
            'name' => ['required', 'string', 'max:120'],
            'badge_url' => ['nullable', 'string', 'max:500'],
        ]);

        $favorite = SportsFavorite::query()->firstOrCreate(
            [
                'user_id' => $request->user()->id,
                'kind' => $validated['kind'],
                'sport_slug' => $validated['sport_slug'],
                'name' => trim($validated['name']),
            ],
            [
                'badge_url' => $validated['badge_url'] ?? null,
            ],
        );

        return response()->json(['data' => $favorite], 201);
    }

    public function destroy(Request $request, SportsFavorite $favorite): JsonResponse
    {
        abort_unless($favorite->user_id === $request->user()->id, 403);
        $favorite->delete();

        return response()->json(['deleted' => true]);
    }
}
