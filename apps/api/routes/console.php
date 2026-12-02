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

Schedule::call(function () {
    $now = CarbonImmutable::now();
    app(Rollups::class)->run($now);
    app(Rollups::class)->prune($now);
})->name('monitors.rollups')->everyFiveMinutes()->withoutOverlapping(10);
