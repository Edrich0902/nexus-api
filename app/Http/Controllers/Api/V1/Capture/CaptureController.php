<?php

namespace App\Http\Controllers\Api\V1\Capture;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Capture\CommitCaptureRequest;
use App\Http\Requests\Api\V1\Capture\IdentifyCaptureRequest;
use App\Http\Resources\Api\V1\Media\MediaAssetResource;
use App\Integrations\Gemini\Exceptions\GeminiException;
use App\Integrations\Gemini\Exceptions\GeminiQuotaException;
use App\Services\Capture\CaptureService;
use Illuminate\Http\JsonResponse;

class CaptureController extends Controller
{
    public function __construct(
        private readonly CaptureService $capture,
    ) {}

    public function identify(IdentifyCaptureRequest $request): JsonResponse
    {
        try {
            $result = $this->capture->identify(
                $request->user(),
                $request->file('file'),
                $request->validated('hint'),
            );
        } catch (GeminiQuotaException $e) {
            return response()->json([
                'message' => 'Label reading is busy right now. Try again shortly.',
                'retry_after' => $e->retryAfterSeconds,
            ], 429);
        } catch (GeminiException) {
            return response()->json([
                'message' => 'Could not read this photo. Fill in the details manually.',
            ], 422);
        }

        return response()->json([
            'media' => new MediaAssetResource($result['media']),
            'identification' => $result['identification'],
        ]);
    }

    public function commit(CommitCaptureRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->capture->commit(
            $request->user(),
            (int) $validated['media_id'],
            (string) $validated['kind'],
            $validated['fields'],
            isset($validated['rating']) ? (float) $validated['rating'] : null,
        );

        return response()->json($result, 201);
    }
}
