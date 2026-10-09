<?php

namespace App\Http\Controllers\Api\V1\Push;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Push\RegisterPushDeviceRequest;
use App\Models\Push\PushDevice;
use App\Services\Push\PushDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PushDeviceController extends Controller
{
    public function __construct(
        private readonly PushDeviceService $devices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->devices->forUser($request->user())
                ->map(fn (PushDevice $device) => $this->present($device))
                ->values(),
        ]);
    }

    public function store(RegisterPushDeviceRequest $request): JsonResponse
    {
        $device = $this->devices->register($request->user(), $request->validated());

        return response()->json($this->present($device), $device->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, int $device): Response
    {
        $this->devices->unregister($request->user(), $device);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PushDevice $device): array
    {
        return [
            'id' => $device->id,
            'platform' => $device->platform,
            'device_name' => $device->device_name,
            'app_version' => $device->app_version,
            'last_seen_at' => $device->last_seen_at?->toIso8601String(),
        ];
    }
}
