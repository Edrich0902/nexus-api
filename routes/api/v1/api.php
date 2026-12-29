<?php

use App\Http\Controllers\Api\V1\MetaController;
use Illuminate\Support\Facades\Route;

Route::get('/meta', MetaController::class)->middleware('throttle:meta');

require __DIR__.'/auth.php';
require __DIR__.'/hub.php';
require __DIR__.'/spotify.php';
require __DIR__.'/github.php';
require __DIR__.'/sports.php';
require __DIR__.'/f1.php';
require __DIR__.'/cellar.php';
require __DIR__.'/kitchen.php';
require __DIR__.'/beer.php';
require __DIR__.'/spirits.php';
require __DIR__.'/library.php';
require __DIR__.'/food-drink.php';
require __DIR__.'/media.php';
require __DIR__.'/analysis.php';
require __DIR__.'/admin.php';
require __DIR__.'/devices.php';
require __DIR__.'/capture.php';
require __DIR__.'/digest.php';
require __DIR__.'/goals.php';
require __DIR__.'/photography.php';
