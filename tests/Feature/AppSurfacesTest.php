<?php

namespace Tests\Feature;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The pages this application actually serves, and who may see them.
 *
 * Was `StarterKitTest`, and the rename is the point. Its first case was called
 * `test_welcome_page_loads` and asserted `GET / === 200`. The welcome page
 * stopped being served the day the lab took the root route, so from then on
 * that check passed by rendering the LAB -- green, and measuring something
 * adjacent to its own name. A name is part of what a test asserts: it is the
 * only part a reader sees when deciding whether a surface is covered.
 *
 * So the route cases now name the COMPONENT they expect. A 200 from the wrong
 * page is the failure this file exists to catch, and a status code cannot
 * catch it.
 */
class AppSurfacesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_root_route_renders_the_lab(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Lab'));
    }

    /**
     * Every page file is reachable, or it is not a page.
     *
     * `Welcome.tsx` outlived its route by a whole redesign. Nothing referenced
     * it, nothing routed to it, and it was still compiled into the client
     * bundle on every build -- invisible precisely because an unreachable page
     * breaks nothing. That is the shape worth guarding: not one stale file, but
     * a file whose absence from the app is undetectable.
     *
     * There is deliberately NO allowlist. A page rendered dynamically would
     * fail this and should -- whoever adds one can decide in the open what to
     * do about it, which is not a decision a pre-agreed exemption list leaves
     * anyone room to make.
     */
    public function test_every_inertia_page_file_is_rendered_by_a_route(): void
    {
        $pages = collect(File::allFiles(resource_path('js/Pages')))
            ->filter(fn ($file) => $file->getExtension() === 'tsx')
            ->map(function ($file) {
                $directory = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePath());
                $name = $file->getBasename('.tsx');

                return $directory === '' ? $name : $directory.'/'.$name;
            })
            ->sort()
            ->values();

        $source = collect(File::allFiles(app_path()))
            ->merge(File::allFiles(base_path('routes')))
            ->filter(fn ($file) => $file->getExtension() === 'php')
            ->map(fn ($file) => (string) file_get_contents($file->getPathname()))
            ->implode("\n");

        // A self-check on the scan, not on the app. If this stops finding the
        // lab -- a renamed helper, a moved directory -- then the scan matches
        // nothing, every page reads as an orphan, and a green "no orphans"
        // below would have meant only that the search was broken.
        $this->assertStringContainsString(
            "Inertia::render('Lab'",
            $source,
            'the page scan found no render call for the lab, so it is the scan that is broken, not the app',
        );

        // Pages published from a package and rendered by THAT package's
        // controller, which this source scan cannot see. Each one is held to the
        // same bar by a different route: its named route must be mounted here,
        // or it is an orphan like any other. (ChangeCouncilActsAsTheOwnerTest
        // checks the Council pages actually render.)
        $packagePages = [];
        foreach ($packagePages as $page => $route) {
            $this->assertTrue(Route::has($route), "{$page} is published from a package, but its route {$route} is not mounted");
        }

        $orphans = $pages
            ->reject(fn (string $page) => array_key_exists($page, $packagePages))
            ->reject(fn (string $page) => str_contains($source, "Inertia::render('".$page."'"))
            ->values()
            ->all();

        $this->assertSame([], $orphans, sprintf(
            'these page files are compiled into every build and served by nothing: %s. Route them or delete them.',
            implode(', ', $orphans),
        ));
    }

    /** @return array<string, array{string, string}> */
    public static function removedAccountRoutes(): array
    {
        return [
            'dashboard' => ['GET', '/dashboard'],
            'settings' => ['GET', '/settings'],
            'profile settings' => ['GET', '/settings/profile'],
            'password settings' => ['GET', '/settings/password'],
            'login page' => ['GET', '/login'],
            'login' => ['POST', '/login'],
            'logout' => ['POST', '/logout'],
            'register page' => ['GET', '/register'],
            'forgot password page' => ['GET', '/forgot-password'],
            'forgot password' => ['POST', '/forgot-password'],
            'reset password page' => ['GET', '/reset-password/some-token'],
            'reset password' => ['POST', '/reset-password'],
            'profile update' => ['PUT', '/user/profile-information'],
            'password update' => ['PUT', '/user/password'],
            'confirm password page' => ['GET', '/user/confirm-password'],
            'confirm password' => ['POST', '/user/confirm-password'],
            'password confirmation status' => ['GET', '/user/confirmed-password-status'],
        ];
    }

    /**
     * The starter kit's account area is gone (owner, 2026-11-07: "we don't need
     * user auth at all"). Every one of its routes is a plain 404 -- not a
     * redirect to a login page that no longer exists, which would be a 500.
     */
    #[DataProvider('removedAccountRoutes')]
    public function test_the_account_area_is_gone(string $method, string $uri): void
    {
        $response = $this->call($method, $uri);

        $response->assertNotFound();
        $this->assertFalse($response->isRedirect(), "{$method} {$uri} redirected");
    }

    /**
     * Nothing can send anyone to sign in: no route asks for `auth` or `guest`,
     * and there is no login route to be sent to.
     */
    public function test_no_route_asks_for_a_session_and_there_is_no_login_route(): void
    {
        app(HttpKernel::class);
        $asking = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && preg_match('/^(auth|guest|password\.confirm|verified)(:|$)/', $middleware)) {
                    $asking[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$middleware;
                }
            }
        }

        $this->assertSame([], $asking);
        $this->assertFalse(Route::has('login'));
        $this->assertFalse(Route::has('dashboard'));
    }

    /** With the account area gone, the lab and the Council still open with no session. */
    public function test_the_labs_open_as_the_configured_owner_with_no_session(): void
    {
        config(['council.owners' => ['owner@example.test']]);

        foreach (['/' => 'Lab', '/docs' => 'Lab', '/sites' => 'Lab'] as $path => $component) {
            $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component($component)
                ->where('auth.user.email', 'owner@example.test'));
        }
    }
}
