<?php

use App\Http\Controllers\Api\V1\Digest\WeeklyDigestController;
use Illuminate\Support\Facades\Route;

Route::prefix('digest')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/', [WeeklyDigestController::class, 'index']);
    Route::get('/{weekStart}', [WeeklyDigestController::class, 'show']);
});
