<?php

use App\Http\Controllers\Api\V1\Push\PushDeviceController;
use Illuminate\Support\Facades\Route;

Route::prefix('devices')->middleware(['auth:sanctum', 'throttle:devices'])->group(function (): void {
    Route::get('/', [PushDeviceController::class, 'index']);
    Route::post('/', [PushDeviceController::class, 'store']);
    Route::delete('/{device}', [PushDeviceController::class, 'destroy'])->whereNumber('device');
});
