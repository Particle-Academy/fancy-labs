<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\Sites\Charlotte\SiteCharlotteAssets;
use App\Lab\Sites\Charlotte\SiteCharlotteContexts;
use App\Lab\Sites\Charlotte\SiteCharlotteEvents;
use App\Lab\Sites\Charlotte\SiteCharlottePages;
use App\Lab\Sites\Charlotte\SiteCharlotteRenderer;
use App\Lab\Sites\Charlotte\SiteCharlotteScope;
use App\Lab\Sites\Charlotte\SiteCritiqueBaseline;
use Charlotte\Critique\PageRenderer;
use Charlotte\Drafts\PageRepository;
use Charlotte\Events\EventLog;
use Charlotte\Policy\AssetCatalogue;
use Charlotte\Policy\LinkPolicy;
use Charlotte\Runtime\TurnContextFactory;
use Charlotte\Storage\DatabaseEventLog;
use Illuminate\Support\ServiceProvider;

final class LabCharlotteServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SiteCharlotteScope::class);
        // The page as the critic saw it before its revision, judged after the lane (one job).
        $this->app->scoped(SiteCritiqueBaseline::class);
        $this->app->bind(PageRepository::class, SiteCharlottePages::class);
        $this->app->bind(AssetCatalogue::class, SiteCharlotteAssets::class);
        $this->app->bind(TurnContextFactory::class, SiteCharlotteContexts::class);
        // The lab's draft capture is Charlotte's renderer, so a Charlotte lane
        // runs render, critique, revise (config charlotte.critique).
        $this->app->bind(PageRenderer::class, SiteCharlotteRenderer::class);
        $this->app->bind(EventLog::class, fn () => new SiteCharlotteEvents(
            new DatabaseEventLog($this->app['db']->connection()), $this->app->make(SiteCharlotteScope::class),
        ));
        $this->app->bind(LinkPolicy::class, fn () => new LinkPolicy($this->app->make(SiteCharlotteScope::class)->linkOrigins()));
    }
}
