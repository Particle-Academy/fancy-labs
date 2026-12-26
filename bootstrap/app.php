<?php

use App\Http\Middleware\ActAsTheLabOwner;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Database\WorktreeDatabaseGuard;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            require __DIR__.'/../routes/site-captures.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Genie's front door serves flabs.gen over https and reaches this app
        // over http on loopback. Trust it -- and only it -- for the forwarded
        // scheme and host, or every rendered URL is http and the browser blocks
        // the bundle as mixed content.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // The lab's actor is the owner (ActAsTheLabOwner). Resolve it before
        // anything that keys on the user -- throttle, auth -- or a route's
        // rate limit counts the first request under the IP and the rest under
        // the owner.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ActAsTheLabOwner::class);
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            // council/api/* is the Change Council's JSON API: a signed-out caller
            // gets a 401, not a redirect to a login page it cannot render.
            fn (Request $request) => $request->is('api/*', 'lab/sites/*/live', 'lab/sites/*/live/*', 'lab/tests/draft', 'council/api/*'),
        );
    })->create();

WorktreeDatabaseGuard::register($app);

return $app;
