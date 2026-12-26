<?php

declare(strict_types=1);

namespace App\Providers;

use App\Flow\LabNodes;
use App\Flow\LabRouteClient;
use FancyFlow\Capabilities\LlmClient as RouteLlmClient;
use FancyFlow\ExecutorRegistry;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Nodes\Support\EchoHttpClient;
use FancyFlow\Nodes\Support\HttpClient;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the lab's own node kinds and executors.
 *
 * ## The one thing to get right here
 *
 * Kinds go into the CONTAINER'S `NodeKindRegistry` — the same singleton
 * `FlowRunner` resolves and, since `fancy-flow-mcp` 0.3.0, the same one the MCP
 * authoring catalogue copies from. Registering into a private registry of our
 * own would give us nodes that run but cannot be authored, which is precisely
 * the split that made a consumer's MCP unable to build their real workflows.
 *
 * Done in `boot()`, not `register()`. `fancy-flow-php` binds the registry as a
 * singleton in ITS `register()`, so resolving it here in ours would be a race
 * on provider order. `fancy-flow-mcp` resolves the registry lazily inside its
 * binding for the mirror-image reason — a host registers in `boot()`, which may
 * run after the MCP's own provider.
 *
 * ## Why both halves, together
 *
 * A kind with no executor authors cleanly and fails at run time; an executor
 * with no kind runs but is invisible to the agent and routes through a single
 * `out`. The lab needs both to be true at once, and registering them side by
 * side in one place is what keeps them from drifting apart.
 */
final class LabFlowServiceProvider extends ServiceProvider
{
    /**
     * The lab is HERMETIC by construction, and that is decided here.
     *
     * `api_request` and `webhook_out` take an injectable `HttpClient`. Binding
     * the package's deterministic `EchoHttpClient` means a scenario can require
     * those nodes -- and be judged on whether it wires them correctly -- without
     * the verdict depending on a hostname resolving.
     *
     * IT MUST BE `register()`, NOT `boot()`. `FancyFlowServiceProvider` builds
     * its `ExecutorDeps` with `$app->make(HttpClient::class)` the first time
     * `ExecutorRegistry` is resolved -- and this provider's own `boot()` resolves
     * it, during app boot. Binding later than that rebinds a container entry
     * nothing will read again, which looks exactly like it worked.
     *
     * The first attempt bound it from the console command, after boot, and the
     * lab kept trying to reach `partner-api.example.com`.
     */
    public function register(): void
    {
        $this->app->singleton(HttpClient::class, static fn (): HttpClient => new EchoHttpClient);

        // The router's model, deterministic on every lane: see LabRouteClient.
        // Bound here for the same reason as the HTTP client — the package wires
        // capabilities from its own boot(), which runs before this provider's.
        $this->app->singleton(RouteLlmClient::class, static fn (): RouteLlmClient => new LabRouteClient);
    }

    public function boot(): void
    {
        LabNodes::registerKinds($this->app->make(NodeKindRegistry::class));
        LabNodes::registerExecutors($this->app->make(ExecutorRegistry::class));
    }
}
