<?php

namespace App\Http\Controllers\Api\V1\Sports;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Sports\SportsEventResource;
use App\Services\Sports\SportsHomeService;
use App\Services\Sports\SportsOverviewService;
use App\Services\Sports\SportsSyncDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SportsController extends Controller
{
    public function __construct(
        private readonly SportsOverviewService $overview,
        private readonly SportsHomeService $home,
    ) {}

    public function status(): JsonResponse
    {
        return response()->json($this->overview->status());
    }

    public function sync(Request $request, SportsSyncDispatcher $dispatcher): JsonResponse
    {
        $type = (string) $request->input('type', 'all');

        $dispatcher->dispatch($type);

        return response()->json([
            'message' => 'Sports sync queued.',
            'type' => $type === '' ? 'all' : $type,
        ]);
    }

    public function home(): JsonResponse
    {
        return response()->json($this->home->getSnapshot());
    }

    public function sport(string $sport): JsonResponse
    {
        return response()->json($this->overview->overview($sport));
    }

    public function events(Request $request, string $sport): AnonymousResourceCollection
    {
        $perPage = (int) $request->integer('per_page', 20);

        return SportsEventResource::collection(
            $this->overview->events($sport, $perPage),
        );
    }

    public function event(int $id): SportsEventResource
    {
        return new SportsEventResource($this->overview->event($id));
    }
}
