<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use App\Lab\FlowTools;
use App\Lab\LabHarnessSessions;
use App\Lab\Overseer\DatabaseMemory;
use App\Lab\Overseer\OverseerTools;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteTools;
use App\Models\User;
use Illuminate\Support\ServiceProvider;
use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\Contracts\EvictionSink;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;

/**
 * Puts the lab's tools into the harness, so a MODE can name them.
 *
 * ## Why the tools are registered lazily
 *
 * `registerFactory` rather than `register`: resolving the flow tools performs
 * an MCP handshake, and resolving the document tools touches the filesystem.
 * Neither should happen while the container is booting — every artisan command,
 * every queue worker and every unrelated web request would pay for it, and a
 * lab whose `route:list` opens a network connection is a lab nobody can debug.
 *
 * The factory runs when a mode that names the tool actually starts a run.
 *
 * ## Why the document tools are per-kind
 *
 * A brief asking for a spreadsheet is answered with `write_workbook` and
 * nothing else. Offering all three writers would let an agent answer a
 * spreadsheet brief with a slide deck, and the semantic reviewer would then be
 * judging a choice the lab never meant to put in front of it.
 */
final class LabHarnessServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(LabHarnessSessions::class);
        // One artifact directory per PROCESS, rebound per run by the docs lab.
        //
        // Scoped rather than a singleton: a queue worker handling two runs in
        // one process must not have the second run's checker read the first
        // run's file. `scoped` is reset between jobs; `singleton` is not, and
        // the difference is a lab that silently grades the wrong document.
        $this->app->scoped(Artifacts::class, fn (): Artifacts => new Artifacts(
            storage_path('app/lab-artifacts/'.date('Ymd-His').'-'.bin2hex(random_bytes(4))),
        ));

        // The bounded window and the place things go when they leave it, bound
        // TOGETHER. A window with no sink is the worst available configuration
        // -- cheap context, agent blind to its own earlier work -- so these are
        // one class and one binding rather than two that can drift apart.
        $this->app->singleton(DatabaseMemory::class);
        $this->app->bind(EvictionSink::class, DatabaseMemory::class);
        $this->app->bind(ContextRecall::class, DatabaseMemory::class);
    }

    public function boot(): void
    {
        $registry = $this->app->make(ToolRegistry::class);

        $this->registerFlowTools($registry);
        $this->registerDocumentTools($registry);
        $this->registerOverseerTools($registry);
        $this->registerSiteTools($registry);
    }

    /**
     * The flow-authoring tools, from whichever path is available.
     *
     * `FlowTools::resolve()` prefers a real MCP round trip and falls back to
     * in-process tool objects, recording which it used. That choice is not the
     * harness's business — it is a claim the lab makes about what it tested —
     * so this registers whatever comes back and leaves the labelling where it
     * already lives.
     */
    private function registerFlowTools(ToolRegistry $registry): void
    {
        $registry->registerProvider(function (Session $session): array {
            // Only for a mode that actually wants them.
            //
            // `ToolRegistry::resolve()` runs EVERY provider on every resolve,
            // whatever names were asked for — so without this guard a document
            // run paid for the flow tools' MCP handshake before it could send a
            // single message. That handshake is currently blocked upstream (see
            // FlowTools) and takes the full 30-second HTTP timeout, so every
            // docs scenario failed as "the build did not complete" with a cURL
            // timeout, and the finding read as a document defect.
            //
            // Found by running the lab rather than by reading it: the offline
            // tests were green throughout, because none of them resolves a tool.
            if ($session->mode() !== 'flow_build') {
                return [];
            }

            $supplied = $this->app->make(LabHarnessSessions::class)->flowToolsFor($session);
            if ($supplied !== null) {
                return $supplied->tools;
            }
            // A watched build must keep the exact transport it recorded. An
            // unbound reconstructed scope cannot silently choose another one.
            if (str_starts_with($session->scope(), 'flow-lab-build:')) {
                throw new \LogicException('The watched flow session has no bound tool transport.');
            }

            return FlowTools::resolve()->tools;
        });
    }

    /**
     * The Overseer's own tools.
     *
     * Registered as a provider guarded on the mode, for the reason the flow
     * tools carry in full: `ToolRegistry::resolve()` runs EVERY provider on
     * every resolve regardless of which names were asked for, so an unguarded
     * provider makes every unrelated run pay for it.
     */
    private function registerOverseerTools(ToolRegistry $registry): void
    {
        $registry->registerProvider(function (Session $session): array {
            if ($session->mode() !== 'overseer') {
                return [];
            }

            return (new OverseerTools)->all();
        });
    }

    private function registerSiteTools(ToolRegistry $registry): void
    {
        $registry->registerProvider(function (Session $session): array {
            if ($session->mode() !== 'site_builder' || ! $session->participant() instanceof User
                || $session->participant()->email !== 'lab@flabs.local'
                || preg_match('/\Asites-lab-build:([1-9][0-9]{0,17}):[a-f0-9]{24}\z/', $session->scope(), $match) !== 1) {
                return [];
            }

            return (new SiteTools($this->app->make(SiteSessions::class), (int) $match[1]))->forLane();
        });
    }

    private function registerDocumentTools(ToolRegistry $registry): void
    {
        foreach ([DocTools::KIND_WORKBOOK, DocTools::KIND_DECK, DocTools::KIND_DOCUMENT] as $kind) {
            $registry->registerFactory('write_'.$kind, function () use ($kind): object {
                $tools = new DocTools($this->app->make(Artifacts::class));

                return $tools->forKind($kind)[0];
            });

            $registry->registerFactory('describe_'.$kind.'_schema', function () use ($kind): object {
                $tools = new DocTools($this->app->make(Artifacts::class));

                return $tools->describeFor($kind);
            });
        }
    }
}
