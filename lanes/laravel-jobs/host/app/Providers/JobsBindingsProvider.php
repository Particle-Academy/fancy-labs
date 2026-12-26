<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\ResumeDownloadController;
use App\Listeners\NotifyEmployerOfApplication;
use App\Models\Employer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ParticleAcademy\LaravelJobs\Contracts\AuthorizesEmployers;
use ParticleAcademy\LaravelJobs\Events\ApplicationSubmitted;

/**
 * The bindings a host MUST provide, and the one it must not forget.
 *
 * `laravel-jobs` gates on `AuthorizesEmployers` and `GatesPublishing`, and both
 * REFUSE when unbound. That is the right default and it is the package's best
 * property -- but it is also its least discoverable one, because removing a
 * binding turns the feature OFF rather than opening it up, and nothing says so.
 * A host that forgets one sees a dead portal, not an error.
 *
 * So this file is deliberately the only place either is bound.
 *
 * Part of the lab's `laravel-jobs` host overlay (lanes/laravel-jobs/host),
 * moved from laravel-jobs-reference: the host half a consumer writes, copied
 * over the starter kit after the laravel-jobs candidate is required
 * (App\Lab\Sidecar\SidecarHost::forLaravelJobs), and registered in the host's
 * bootstrap/providers.php by that build.
 *
 * `GatesPublishing` is NOT bound here. This app does not sell listings or
 * moderate publication, so the package's own default applies -- which is exactly
 * the shape most hosts start with, and leaving it unbound keeps that path
 * exercised.
 */
class JobsBindingsProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuthorizesEmployers::class, fn () => new class implements AuthorizesEmployers
        {
            public function allows(Request $request, int|string $employerId): bool
            {
                $user = $request->user();

                if (! $user instanceof User) {
                    return false;
                }

                // The host owns "who may act for this employer". The package
                // cannot know, which is why it asks.
                return Employer::query()
                    ->whereKey($employerId)
                    ->where('user_id', $user->getKey())
                    ->exists();
            }
        });
    }

    public function boot(): void
    {
        /*
         * Registered EXPLICITLY, though Laravel would auto-discover a listener in
         * `app/Listeners` whose `handle()` type-hints the event.
         *
         * Keep the wiring explicit, and preserve Laravel's discovered
         * Class@handle registration when it already exists. Registering both
         * forms notifies the employer twice; repeated boots must not add a
         * second copy either.
         */
        $listeners = Event::getRawListeners()[ApplicationSubmitted::class] ?? [];
        if (! in_array(NotifyEmployerOfApplication::class, $listeners, true)
            && ! in_array(NotifyEmployerOfApplication::class.'@handle', $listeners, true)) {
            Event::listen(ApplicationSubmitted::class, NotifyEmployerOfApplication::class);
        }

        /*
         * The resume download, mounted by the HOST, because serving the file is
         * the host's half of `resume_path` (see ResumeDownloadController for why
         * the obvious implementation, a public disk and Storage::url, is wrong).
         *
         * Registered here rather than in routes/web.php because this host is
         * the lab's starter kit plus an ADDITIVE overlay: the overlay may add
         * files but never replace one of the starter kit's. The starter kit has
         * real auth (Fortify), so `auth` redirects a guest to its own `login`
         * route, and laravel-jobs-reference's stub /login is not needed.
         */
        Route::middleware(['web', 'auth'])
            ->get('/applications/{application}/resume', ResumeDownloadController::class)
            ->whereNumber('application')
            ->name('applications.resume');
    }
}
