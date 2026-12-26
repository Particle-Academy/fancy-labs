<?php

/*
 * The `cowork` benchmark's Laravel host, served by PHP's built-in server: the
 * host's own public/index.php, plus the half particle-academy/fancy-cowork
 * leaves to its consumer, the HOST CONTRACTS. Run with the host (the starter
 * kit + the fancy-cowork candidate + Reverb) as the working directory:
 *
 *   php -d auto_prepend_file=<record-classes.php> -S 127.0.0.1:<port> laravel-router.php
 *
 * CW_BIND=none binds nothing, which is a fresh install: every route must
 * refuse with its named reason. Otherwise the contracts read the scenario the
 * driver writes to CW_SCENARIO before each scenario:
 *
 *   { "config": {...}, "members": ["a", "b"], "grants": {"a": ["*"], ...} }
 *
 * - identify: the `X-Lab-Peer` header the browser app sends on every request
 *   (a lowercase name). A header and not a cookie: the `web` group's
 *   EncryptCookies drops a cookie it did not encrypt. Each peer is its own
 *   browser context, so a peer cannot send another's header by accident; a
 *   real host would read its own auth here.
 * - members: the scenario's list. authorize: the scenario's ability globs.
 * - config: the scenario's session config, as the package reads it.
 * - middleware: one HOST middleware in front of the defaults, refusing an
 *   `app` intent whose topic is `lab.blocked` (403 lab.host-refused).
 *
 * Routes added here: GET /lab/health (also hands the page its XSRF cookie).
 * Every request is appended to CW_EVENTS as one JSON line.
 */

declare(strict_types=1);

use FancyCowork\Facades\Cowork;
use FancyCowork\Participant;
use FancyCowork\Session;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';

$scenario = static function (): array {
    $file = getenv('CW_SCENARIO');
    $decoded = is_string($file) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

    return is_array($decoded) ? $decoded : [];
};

$peerOf = static function (Request $request): ?string {
    $ref = $request->header('X-Lab-Peer');

    return is_string($ref) && preg_match('/^[a-z][a-z0-9-]{0,31}$/', $ref) === 1 ? $ref : null;
};

$app->booted(static function () use ($scenario, $peerOf): void {
    // The socket server is Genie's WebSockets service (Pusher protocol), whose
    // connection Genie hands every process as REVERB_*. The package publishes
    // to it with its own `fancy-pusher` driver: no Reverb, no Pusher SDK. The
    // values are read from the environment here and never written anywhere.
    config([
        'broadcasting.default' => 'genie',
        'broadcasting.connections.genie' => [
            'driver' => 'fancy-pusher',
            'key' => getenv('REVERB_APP_KEY') ?: null,
            'secret' => getenv('REVERB_APP_SECRET') ?: null,
            'app_id' => getenv('REVERB_APP_ID') ?: null,
            'options' => [
                'host' => getenv('REVERB_HOST') ?: null,
                'port' => (int) (getenv('REVERB_PORT') ?: 443),
                'scheme' => getenv('REVERB_SCHEME') ?: 'https',
            ],
        ],
    ]);

    Route::middleware('web')->get('/lab/health', static fn () => response()->json(['ok' => true]));

    if (getenv('CW_BIND') === 'none') {
        return;
    }

    // The host's presence settings (plan section 11, Live presence and expiry), when a
    // scenario sets them; a release without them simply ignores the keys.
    if (is_array($scenario()['presence'] ?? null)) {
        // The scenario speaks the spec's names (idleMs, emptyMs, endWhenStarterLeaves);
        // fancy-cowork-php's config keys are snake_case. Passed through unmapped, the
        // host silently kept its 120 s default and the expiry check could never pass.
        $presence = $scenario()['presence'];
        $names = ['idleMs' => 'idle_ms', 'emptyMs' => 'empty_ms', 'endWhenStarterLeaves' => 'end_when_starter_leaves'];
        foreach ($names as $spec => $key) {
            if (array_key_exists($spec, $presence)) {
                config(["fancy-cowork.presence.{$key}" => $presence[$spec]]);
            }
        }
    }

    Cowork::identify(static function (Request $request) use ($peerOf, $scenario): ?Participant {
        $ref = $peerOf($request);

        // actingFor, when the scenario says one person runs inside another's account (mirrored's admin).
        $acting = $ref === null ? null : ($scenario()['acting'][$ref] ?? null);

        return $ref === null ? null : new Participant(ref: $ref, label: strtoupper($ref), actingFor: is_string($acting) ? $acting : null);
    });
    Cowork::members(static fn (Session $session, Participant $p): bool => in_array($p->ref, (array) ($scenario()['members'] ?? []), true));
    Cowork::authorize(static function (Participant $p, string $ability) use ($scenario): bool {
        foreach ((array) ($scenario()['grants'][$p->ref] ?? []) as $glob) {
            if (is_string($glob) && Str::is($glob, $ability)) {
                return true;
            }
        }

        return false;
    });
    Cowork::config(static fn (Session $session): array => (array) ($scenario()['config'] ?? []));
    Cowork::middleware(static fn (array $defaults): array => [
        static function ($ctx, array $intent, Closure $next): array {
            if (($intent['kind'] ?? null) === 'app' && ($intent['topic'] ?? null) === 'lab.blocked') {
                return ['allow' => false, 'reason' => 'lab.host-refused', 'status' => 403];
            }

            return $next($ctx, $intent);
        },
        ...$defaults,
    ]);
});

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

$events = getenv('CW_EVENTS');
if (is_string($events) && $events !== '') {
    $body = json_decode((string) $response->getContent(), true);
    $sent = json_decode((string) $request->getContent(), true);
    file_put_contents($events, json_encode([
        'at' => (int) (microtime(true) * 1000),
        'type' => 'request',
        'method' => $request->getMethod(),
        'path' => '/'.ltrim($request->path(), '/'),
        'peer' => $peerOf($request),
        'kind' => is_array($sent) && is_array($sent['intent'] ?? null) ? ($sent['intent']['kind'] ?? null) : null,
        'status' => $response->getStatusCode(),
        'reason' => is_array($body) ? ($body['reason'] ?? null) : null,
        'error' => $response->getStatusCode() >= 500 && is_array($body) ? mb_substr((string) ($body['message'] ?? ''), 0, 300) : null,
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
}
