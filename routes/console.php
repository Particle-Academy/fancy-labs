<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// No model calls: settle dead workers at their reserved maximum. The host
// runs Laravel's scheduler; account access also reconciles its own session.
Schedule::command('sites:budget-expire')->everyMinute()->withoutOverlapping(5);

// Storage garbage collection (App\Lab\Gc\LabGc, owner 2026-11-15): the daily
// sweep, the dry run Records > Storage shows (every six hours: it measures every
// file, which takes minutes), and the disk guard, which
// runs an urgent sweep when the drive drops below lab.gc.guard_free_gb.
Schedule::command('lab:gc --scheduled')->dailyAt('04:30')->withoutOverlapping(180)->runInBackground();
Schedule::command('lab:gc --dry-run')->everySixHours(17)->withoutOverlapping(60)->runInBackground();
Schedule::command('lab:gc --guard')->everyTenMinutes()->withoutOverlapping(60)->runInBackground();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
