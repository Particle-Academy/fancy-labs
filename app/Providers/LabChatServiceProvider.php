<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\Overseer\Chat\LabChatActor;
use App\Lab\Overseer\Chat\OverseerBackend;
use App\Lab\Overseer\Chat\OverseerHarness;
use App\Lab\Overseer\Chat\OverseerThreads;
use App\Lab\Overseer\Chat\PrismOverseerHarness;
use FancyChat\FancyChat;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

/**
 * The Overseer's chat runs on the Fancy agent chat framework (owner,
 * 2026-11-15: "the overseer agent should be using the fancy chat so we have a
 * real dogfooded test").
 *
 * fancy-chat-php refuses every route until the host binds an actor and an
 * access rule. Here:
 *
 * - the actor is the lab owner, as a human ({@see LabChatActor});
 * - a thread is reachable only if it is one of the Overseer's, and only the
 *   CURRENT one can be written to or decided on (a retired conversation is a
 *   record, read-only);
 * - the backend is the Overseer on Prism Harness ({@see OverseerBackend}),
 *   whose harness is resolved per turn so a test can script it.
 *
 * Bound in a provider rather than a route so the queue worker that runs
 * fancy-chat's `RunTurn` has the backend too.
 */
final class LabChatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OverseerHarness::class, PrismOverseerHarness::class);
    }

    public function boot(): void
    {
        $this->app->make(FancyChat::class)
            ->actor(static fn (Request $request): ?array => LabChatActor::resolve($request))
            ->access(function (Request $request, string $threadId, string $ability): bool {
                $threads = $this->app->make(OverseerThreads::class);

                return $ability === 'read' ? $threads->exists($threadId) : $threads->isCurrent($threadId);
            })
            ->backend(new OverseerBackend);
    }
}
