<?php

use App\KitSite\FormController;
use App\KitSite\SiteController;
use Illuminate\Support\Facades\Route;

// The kit site host's routes. Well-known files (robots.txt, sitemap.xml,
// llms.txt) are fancy-x-files', registered by its provider from
// config/x-files.php; cookie consent is fancy-compliance's own routes.

Route::post('/forms/{form}', FormController::class)->where('form', '[a-z0-9-]+');
Route::get('/beacon', [SiteController::class, 'beacon']);
Route::get('/tiles/{z}/{x}/{y}.png', [SiteController::class, 'tile'])->whereNumber(['z', 'x', 'y']);
Route::get('/run-media/{file}', [SiteController::class, 'media'])->where('file', '[a-f0-9]{64}[.](webp|png|jpg)');
// The lab's probe: how many rows a run's forms and beacons left. Registered only
// when the lab serves the host for a run (KIT_SITE_LAB_PROBE=1).
if (config('kitsite.probe')) {
    Route::get('/__lab/counts', [SiteController::class, 'counts']);
}

// A report page's data context for new input values (Site.tsx loadData).
Route::get('/__data/{path?}', [SiteController::class, 'data'])->where('path', '.*');
Route::get('/{path?}', SiteController::class)->where('path', '^(?!build/|fancy-compliance/|fancy-captcha/|__lab/|__data/).*$');
