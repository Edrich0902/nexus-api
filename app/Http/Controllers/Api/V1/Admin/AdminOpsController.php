<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminOpsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminOpsController extends Controller
{
    public function __construct(
        private readonly AdminOpsService $ops,
    ) {}

    public function overview(): JsonResponse
    {
        return response()->json($this->ops->overview());
    }

    public function jobs(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));
        $queue = $request->filled('queue') ? (string) $request->string('queue') : null;

        return response()->json($this->ops->pendingJobs($perPage, $queue));
    }

    public function failedJobs(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->integer('per_page', 25)));

        return response()->json($this->ops->failedJobs($perPage));
    }

    public function showFailedJob(string $uuid): JsonResponse
    {
        $job = $this->ops->failedJob($uuid);
        if ($job === null) {
            return response()->json(['message' => 'Failed job not found.'], 404);
        }

        return response()->json($job);
    }

    public function retryFailedJob(string $uuid): JsonResponse
    {
        $this->ops->retryFailedJob($uuid);

        return response()->json(['message' => 'Job queued for retry.', 'uuid' => $uuid]);
    }

    public function forgetFailedJob(string $uuid): JsonResponse
    {
        $this->ops->forgetFailedJob($uuid);

        return response()->json(['message' => 'Failed job forgotten.', 'uuid' => $uuid]);
    }
}
