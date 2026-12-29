<?php

use App\Http\Controllers\Api\V1\Sports\MatchdayController;
use App\Http\Controllers\Api\V1\Sports\SportsController;
use App\Http\Controllers\Api\V1\Sports\SportsFavoriteController;
use App\Http\Controllers\Api\V1\Sports\SportsHubController;
use Illuminate\Support\Facades\Route;

Route::prefix('sports')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/matchday', [MatchdayController::class, 'index'])
        ->middleware('throttle:sports-read');
    Route::get('/matchday/{id}/stats', [MatchdayController::class, 'stats'])
        ->whereNumber('id')
        ->middleware('throttle:sports-read');

    Route::get('/search', [SportsHubController::class, 'search'])
        ->middleware('throttle:sports-read');
    Route::get('/leagues/{id}', [SportsHubController::class, 'leagueDetail'])
        ->whereNumber('id')
        ->middleware('throttle:sports-read');
    Route::get('/teams/{slug}', [SportsHubController::class, 'teamDetail'])
        ->middleware('throttle:sports-read');

    Route::get('/favorites', [SportsFavoriteController::class, 'index'])
        ->middleware('throttle:sports-read');
    Route::get('/following/feed', [SportsHubController::class, 'followingFeed'])
        ->middleware('throttle:sports-read');
    Route::post('/favorites', [SportsFavoriteController::class, 'store'])
        ->middleware('throttle:sports-read');
    Route::delete('/favorites/{favorite}', [SportsFavoriteController::class, 'destroy'])
        ->whereNumber('favorite')
        ->middleware('throttle:sports-read');

    Route::get('/status', [SportsController::class, 'status']);
    Route::post('/sync', [SportsController::class, 'sync'])
        ->middleware('throttle:sports-sync');
    Route::get('/home', [SportsController::class, 'home'])
        ->middleware('throttle:sports-read');

    Route::get('/events/{id}/detail', [SportsHubController::class, 'eventDetail'])
        ->whereNumber('id')
        ->middleware('throttle:sports-read');
    Route::get('/events/{id}', [SportsController::class, 'event'])
        ->whereNumber('id')
        ->middleware('throttle:sports-read');

    Route::get('/{sport}', [SportsController::class, 'sport'])
        ->where('sport', 'football|tennis|rugby|golf|darts|field-hockey|cricket')
        ->middleware('throttle:sports-read');

    Route::get('/{sport}/events', [SportsController::class, 'events'])
        ->where('sport', 'football|tennis|rugby|golf|darts|field-hockey|cricket')
        ->middleware('throttle:sports-read');
});
