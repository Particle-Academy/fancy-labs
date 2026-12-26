<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\Judging\Artifacts\KitSiteCollector;
use App\Lab\Judging\Artifacts\SiteCollector;
use Illuminate\Support\ServiceProvider;

/** The website-quality rubric and consensus judging (app/Lab/Judging). */
final class LabJudgingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SiteCollector::class, KitSiteCollector::class);
    }
}
