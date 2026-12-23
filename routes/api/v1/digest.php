<?php

use App\Http\Controllers\Api\V1\Digest\WeeklyDigestController;
use Illuminate\Support\Facades\Route;

Route::prefix('digest')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/', [WeeklyDigestController::class, 'index']);
    Route::get('/periods', [WeeklyDigestController::class, 'periods']);
    Route::get('/period/{type}/{key}', [WeeklyDigestController::class, 'showPeriod']);
    Route::get('/{weekStart}', [WeeklyDigestController::class, 'show']);
});
