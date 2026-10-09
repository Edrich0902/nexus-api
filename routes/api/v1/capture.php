<?php

use App\Http\Controllers\Api\V1\Capture\CaptureController;
use Illuminate\Support\Facades\Route;

Route::prefix('capture')->middleware('auth:sanctum')->group(function (): void {
    Route::post('/identify', [CaptureController::class, 'identify'])
        ->middleware('throttle:capture-identify');
    Route::post('/commit', [CaptureController::class, 'commit'])
        ->middleware('throttle:cellar-write');
});
