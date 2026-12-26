<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

/**
 * Fortify mounts NOTHING here (owner, 2026-11-07: "we don't need user auth at
 * all"). The lab and the Change Council act as the owner on every request
 * (ActAsTheLabOwner), so there is no login, logout, password reset, profile or
 * password page, and no route to send anyone to sign in.
 *
 * The package itself stays installed for now; removing the dependency is a
 * separate change.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Fortify::ignoreRoutes();
    }
}
