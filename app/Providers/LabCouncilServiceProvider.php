<?php

declare(strict_types=1);

namespace App\Providers;

use App\Lab\Owner\FancyPasskeysCeremonies;
use App\Lab\Owner\LazyStepUp;
use App\Lab\Owner\OwnerStepUps;
use App\Lab\Owner\PasskeyCeremonies;
use App\Lab\Owner\PasskeyStepUp;
use ChangeCouncil\Facades\Council;
use FancyPasskeys\Contracts\ChallengeStore;
use FancyPasskeys\Contracts\CredentialStore;
use FancyPasskeys\PasskeyPolicy;
use FancyPasskeys\RelyingParty;
use Illuminate\Support\ServiceProvider;

/**
 * Keeps the shared owner/passkey bindings, authorization and historical
 * step-up adapter. Voting web and API routes are deliberately not mounted.
 */
final class LabCouncilServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The owner's passkey ceremonies, over particle-academy/fancy-passkeys.
        $this->app->bind(PasskeyCeremonies::class, static fn ($app): PasskeyCeremonies => new FancyPasskeysCeremonies(
            $app->make(RelyingParty::class), $app->make(PasskeyPolicy::class), $app->make(ChallengeStore::class), $app->make(CredentialStore::class),
        ));
        $this->app->bind(OwnerStepUps::class, static fn ($app): OwnerStepUps => new OwnerStepUps(
            $app->make(PasskeyCeremonies::class), $app->make('cache')->store(), (int) config('passkeys.policy.challenge_ttl', 300),
        ));
    }

    public function boot(): void
    {
        Council::authorizeOwners();

        // Every request here IS the owner (no sign-in), so anything that can
        // reach the lab could approve as the owner. An owner action therefore
        // needs a fresh passkey assertion bound to that action, made by the
        // human at the device (App\Lab\Owner\PasskeyStepUp), and its
        // verification is recorded in the council audit log.
        Council::requireStepUpUsing(new LazyStepUp(fn () => $this->app->make(PasskeyStepUp::class)));

        // Voting is retired. Keep the shared owner/passkey hooks and audit
        // bindings, without mounting any council web or API routes.
    }
}
