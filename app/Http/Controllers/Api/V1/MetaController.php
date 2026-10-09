<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Public bootstrap info for native clients: version gates, feature flags and
 * the Cloudinary delivery config (cloud name + named variants — never keys).
 */
class MetaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $mobile = (array) config('services.mobile', []);

        return response()->json([
            'api_version' => 'v1',
            'min_app_version' => $mobile['min_version'] ?? ['ios' => '1.0.0', 'android' => '1.0.0'],
            'latest_app_version' => $mobile['latest_version'] ?? '1.0.0',
            'features' => $mobile['features'] ?? [],
            'media' => [
                'cloud_name' => config('media.cloudinary.cloud_name'),
                'variants' => config('media.delivery_variants', []),
            ],
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
