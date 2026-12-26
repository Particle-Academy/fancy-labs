<?php

use App\Http\Controllers\SiteAssetController;
use App\Http\Controllers\SiteFontObjectController;
use App\Http\Controllers\SiteFontProbeController;
use App\Http\Controllers\SiteRenderController;
use Illuminate\Support\Facades\Route;

// Signed expiring per-lane capability, with no web/auth/session middleware.
// The capture URL is minted by the host, never exposed as a builder tool.
Route::get('/sites/{laneId}/render', [SiteRenderController::class, 'show'])
    ->whereNumber('laneId')->middleware('signed:relative')->name('sites.render');

Route::get('/site-assets/{set}/{file}', [SiteAssetController::class, 'show'])
    ->where('set', '[a-f0-9]{64}')->where('file', '[a-f0-9]{64}\.(png|jpg|webp)')
    ->middleware('signed:relative')->name('sites.asset');

Route::get('/site-fonts/{sha}.woff2', [SiteFontObjectController::class, 'font'])->where('sha', '[a-f0-9]{64}');
Route::get('/site-font-licences/{sha}.txt', [SiteFontObjectController::class, 'licence'])->where('sha', '[a-f0-9]{64}');
Route::get('/site-font-notices/{sha}.txt', [SiteFontObjectController::class, 'notice'])->where('sha', '[a-f0-9]{64}');
Route::get('/site-font-probe-assets/{manifest}/{sha}/{expires}/{signature}.woff2', [SiteFontObjectController::class, 'probe'])
    ->where('manifest', '[a-f0-9]{64}')->where('sha', '[a-f0-9]{64}')->where('expires', '[0-9]{10}')->where('signature', '[a-f0-9]{64}')
    ->name('sites.font-probe-asset');
Route::get('/site-font-probes/{manifest}/{batch}', [SiteFontProbeController::class, 'show'])
    ->where('manifest', '[a-f0-9]{64}')->whereNumber('batch')
    ->middleware('signed:relative')->name('sites.font-probe');
