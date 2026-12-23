<?php

use App\Http\Controllers\Api\V1\Goals\GoalController;
use Illuminate\Support\Facades\Route;

Route::prefix('goals')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/', [GoalController::class, 'index']);
    Route::post('/', [GoalController::class, 'store']);
    Route::patch('/{goal}', [GoalController::class, 'update']);
    Route::delete('/{goal}', [GoalController::class, 'destroy']);
});
