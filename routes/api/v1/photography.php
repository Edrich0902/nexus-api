<?php

use App\Http\Controllers\Api\V1\Photography\PhotoController;
use Illuminate\Support\Facades\Route;

Route::prefix('photos')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/stats', [PhotoController::class, 'stats']);

    Route::get('/challenges/current', [PhotoController::class, 'currentChallenge']);
    Route::get('/challenges/history', [PhotoController::class, 'challengeHistory']);
    Route::post('/challenges/generate', [PhotoController::class, 'generateChallenge']);
    Route::post('/challenges/{challenge}/skip', [PhotoController::class, 'skipChallenge']);
    Route::post('/challenges/{challenge}/submit', [PhotoController::class, 'submitChallenge']);

    Route::get('/presets', [PhotoController::class, 'presets']);
    Route::post('/presets', [PhotoController::class, 'storePreset']);
    Route::delete('/presets/{preset}', [PhotoController::class, 'destroyPreset']);

    Route::get('/collections', [PhotoController::class, 'collections']);
    Route::post('/collections', [PhotoController::class, 'storeCollection']);
    Route::delete('/collections/{collection}', [PhotoController::class, 'destroyCollection']);

    Route::get('/', [PhotoController::class, 'index']);
    Route::post('/', [PhotoController::class, 'store']);
    Route::get('/{photo}', [PhotoController::class, 'show']);
    Route::patch('/{photo}', [PhotoController::class, 'update']);
    Route::delete('/{photo}', [PhotoController::class, 'destroy']);
    Route::post('/{photo}/analyze', [PhotoController::class, 'analyze']);
});
