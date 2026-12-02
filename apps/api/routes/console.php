<?php

use App\Monitoring\Rollups;
use App\Monitoring\Scheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run with `php artisan schedule:work`. The 1-minute overlap lock expiry bounds a crashed run.
Schedule::call(fn () => app(Scheduler::class)->tick())->name('monitors.tick')->everySecond()->withoutOverlapping(1);

// Also runnable by hand to backfill. A command, not a closure, so it can run in the background without stalling monitors.tick.
Artisan::command('rollups:run', function () {
    $now = CarbonImmutable::now();
    app(Rollups::class)->run($now);
    app(Rollups::class)->prune($now);
})->purpose('Roll up checks into hourly and daily rows, then prune old data');
Schedule::command('rollups:run')->name('monitors.rollups')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
