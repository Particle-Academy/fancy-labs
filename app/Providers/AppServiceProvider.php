<?php

namespace App\Providers;

use App\Lab\Feedback\AgentInbox;
use App\Lab\Feedback\GenieAgentInbox;
use App\Lab\Feedback\GhIssueTracker;
use App\Lab\Feedback\IssueTracker;
use App\Lab\Graph\GraphPackages;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Sites\BrowserPageCapture;
use App\Lab\Sites\HarnessSiteImprover;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteDraftCapture;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteHarnessPricing;
use App\Lab\Sites\SiteImproverGateway;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SitePageCapture::class, BrowserPageCapture::class);
        $this->app->bind(SiteDraftCapture::class, BrowserPageCapture::class);
        $this->app->bind(SiteModelGateway::class, HarnessSiteModels::class);
        $this->app->bind(SiteGuideSource::class, PublishedSiteGuide::class);
        $this->app->bind(SiteImproverGateway::class, HarnessSiteImprover::class);

        // Exact prices for every lane model, keyed by provider and model, from
        // the one `lab.prices` table (owner, 2026-11-13). A host entry in
        // prism-harness.php wins over the derived one.
        $config = $this->app['config'];
        $config->set('prism-harness.pricing', array_replace_recursive(
            SiteHarnessPricing::table([...array_keys(LaneCatalog::MODELS), (string) $config->get('lab.site_reviewer_model')]),
            (array) $config->get('prism-harness.pricing', []),
        ));

        // The `graph` benchmark's fixture root and timeout (App\Lab\Graph). Its
        // defaults live in GraphPackages, so the kind needs no config/lab.php
        // block; one added there later wins.
        $config->set('lab.graph', GraphPackages::config());

        // Where the lab reports its own errors ([0L] issues) and whom it tells.
        // Tests bind fakes over both, so nothing is filed or sent from a test.
        $this->app->bind(IssueTracker::class, static fn (): IssueTracker => new GhIssueTracker(
            (string) config('flabs.issue_repo'),
            (string) config('flabs.gh_binary', 'gh'),
        ));

        $this->app->bind(AgentInbox::class, static fn (): AgentInbox => new GenieAgentInbox(
            (string) config('flabs.genie_mcp_url', ''),
            (string) config('flabs.genie_terminal_id', ''),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // flabs.gen is `php artisan serve`, which starts its PHP server with only
        // a short list of environment variables. On Windows that list has no
        // TEMP, so every process a PAGE starts fails to write its output ("a
        // temporary file could not be opened"), and no APPDATA or USERPROFILE,
        // where `gh` keeps its login. The [0L] button filed nothing because of
        // it. The CLI and the queue worker keep the whole environment, which is
        // why the same code worked there.
        ServeCommand::$passthroughVariables = array_values(array_unique([
            ...ServeCommand::$passthroughVariables,
            'TEMP', 'TMP', 'APPDATA', 'LOCALAPPDATA', 'USERPROFILE', 'HOME', 'PATHEXT', 'COMSPEC', 'GH_CONFIG_DIR',
            'ProgramFiles',
            // Live credentials stay in the inherited process environment.
            // ServeCommand otherwise strips them when a .env file is present.
            'GENIE_WS_APP_ID', 'GENIE_WS_APP_KEY', 'GENIE_WS_APP_SECRET', 'GENIE_WS_HOST', 'GENIE_WS_PORT', 'GENIE_WS_SCHEME',
            'FANCY_LIVE_HTTP_URL', 'FANCY_LIVE_APP_ID', 'FANCY_LIVE_APP_KEY', 'FANCY_LIVE_APP_SECRET', 'FANCY_LIVE_WS_URL',
            'FLABS_SITE_LIVE_ENABLED',
            // Council reads these from the real environment at send time.
            // Never copy the inbox URL or token into Laravel config.
            'GENIE_INBOX_URL', 'GENIE_INBOX_TOKEN', 'COUNCIL_NOTIFY_GENIE', 'COUNCIL_NOTIFY_TO',
        ]));
    }
}
