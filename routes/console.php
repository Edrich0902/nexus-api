<?php

use App\Jobs\Digest\GenerateWeeklyDigestJob;
use App\Jobs\F1\SyncF1ChampionshipJob;
use App\Jobs\F1\SyncF1SeasonJob;
use App\Jobs\F1\SyncF1SessionDetailJob;
use App\Jobs\Github\SyncAllGithubUsersJob;
use App\Jobs\Sports\SyncEspnLiveScoresJob;
use App\Jobs\Sports\SyncFootballStandingsJob;
use App\Jobs\Sports\SyncRugbyStandingsJob;
use App\Jobs\Sports\SyncSportsDayJob;
use App\Jobs\Sports\SyncSportsFixturesJob;
use App\Jobs\Sports\SyncSportsLeaguesJob;
use App\Jobs\Spotify\SyncAllConnectedUsersJob;
use App\Models\Activity\ActivityEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [ActivityEvent::class]])->dailyAt('03:40');

Schedule::job(new SyncAllConnectedUsersJob('recent'))->everyFifteenMinutes();
Schedule::job(new SyncAllConnectedUsersJob('tops'))->dailyAt('03:15');
Schedule::job(new SyncAllConnectedUsersJob('playlists'))->everyThreeHours();
Schedule::job(new SyncAllGithubUsersJob)->everyThreeHours();

/*
 * Sports: light, staggered waves — micro-jobs chain with fail-fast rate limiting.
 * Intentionally infrequent so free-tier SportsDB + small workers stay invisible.
 */
Schedule::job(new SyncSportsFixturesJob)
    ->everyTwoHours()
    ->withoutOverlapping(30);

Schedule::job(new SyncEspnLiveScoresJob)
    ->everyTwoMinutes()
    ->withoutOverlapping(2);

Schedule::job(new SyncSportsDayJob)
    ->cron('25 */6 * * *')
    ->withoutOverlapping(30);

Schedule::job(new SyncFootballStandingsJob)
    ->dailyAt('05:20')
    ->withoutOverlapping(30);

Schedule::job(new SyncRugbyStandingsJob)
    ->dailyAt('05:35')
    ->withoutOverlapping(30);

Schedule::job(new SyncSportsLeaguesJob)
    ->dailyAt('04:10')
    ->withoutOverlapping(30);

/*
 * F1 / OpenF1: historical free tier only — schedule stays light.
 * Live session windows are not polled (paid).
 */
Schedule::job(new SyncF1SeasonJob)
    ->dailyAt('00:20')
    ->withoutOverlapping(30);

Schedule::job(new SyncF1ChampionshipJob)
    ->dailyAt('00:35')
    ->withoutOverlapping(30);

Schedule::job(new SyncF1SessionDetailJob)
    ->hourly()
    ->withoutOverlapping(30);

Schedule::job(new GenerateWeeklyDigestJob)
    ->weeklyOn(0, '09:00')
    ->withoutOverlapping(30);
