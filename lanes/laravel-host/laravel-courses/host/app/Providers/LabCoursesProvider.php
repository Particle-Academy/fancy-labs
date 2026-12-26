<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ParticleAcademy\LaravelCourses\Contracts\AuthorizesCourseAdmin;

/**
 * The half of laravel-courses a consumer writes, as its AGENTS.md says:
 *
 * - authoring is denied by default, so the host binds its OWN
 *   AuthorizesCourseAdmin (here: the users listed in config/courses_host.php);
 * - self-enrolment is left on the package's default gate (free courses only):
 *   this host sells nothing yet;
 * - the routes are mounted with the `web` group (config/laravel-courses.php),
 *   so a learner signed in with Fortify is the learner.
 *
 * The one lab route, /lab-courses/csrf, primes a visitor's session and CSRF
 * cookies, as any page of the host would.
 */
class LabCoursesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuthorizesCourseAdmin::class, static fn () => new class implements AuthorizesCourseAdmin
        {
            public function allows(Request $request): bool
            {
                $email = $request->user()?->email;

                return is_string($email) && in_array($email, (array) config('courses_host.admins', []), true);
            }
        });
    }

    public function boot(): void
    {
        Route::middleware('web')->get('/lab-courses/csrf', static fn () => response()->noContent());
    }
}
