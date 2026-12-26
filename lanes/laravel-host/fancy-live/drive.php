<?php

declare(strict_types=1);

/*
| The fancy-live benchmark's in-process driver: what needs the host's
| container, its broadcast manager or a configuration the served host does not
| run with, run INSIDE the built host.
|
|   php -d auto_prepend_file=resources/kit-site/record-classes.php \
|       lanes/laravel-host/fancy-live/drive.php <job.json>          (cwd: the host)
|
| job: {"scenarios": <scenarios.json>, "out": <file>, "aux": <fake Pusher URL>, "aux_log": <its request log>, ...}
|
| Every publish goes to the lab's fake Pusher HTTP API (aux-server.php), which
| records the exact bytes it received; a scenario reports the requests that
| arrived while it ran. Observations only; FancyLiveChecks judges them and
| recomputes every signature itself.
*/

use App\Models\User;
use FancyLive\Config;
use FancyLive\LiveFailure;
use FancyLive\Publisher;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';
require __DIR__.'/../common/client.php';

$cred = $doc['credentials'];
$auxLog = (string) $job['aux_log'];

/** Run a call and report what reached the fake Pusher API while it ran. @return array{threw:?string, reason:?string, http_status:?int, requests:list<array<string,mixed>>, elapsed_ms:int} */
$publishing = static function (callable $call) use ($auxLog): array {
    $before = count(lab_aux_requests($auxLog));
    $t = microtime(true);
    $threw = null;
    $reason = null;
    $status = null;
    try {
        $call();
    } catch (Throwable $e) {
        $threw = $e::class.': '.$e->getMessage();
        if ($e instanceof LiveFailure) {
            $reason = $e->reason;
            $status = $e->httpStatus;
        }
    }

    return ['threw' => $threw, 'reason' => $reason, 'http_status' => $status, 'requests' => array_slice(lab_aux_requests($auxLog), $before),
        'elapsed_ms' => (int) round((microtime(true) - $t) * 1000)];
};

/** The package's own Laravel driver, as the host's broadcast manager builds it. */
$driver = static fn (Application $app) => $app->make(BroadcastManager::class)->connection('fancy-live');

/** A channel-auth request as the browser's Pusher client sends it. */
$authRequest = static function (string $channel, ?User $user, array $extra = []): Request {
    $request = Request::create('/broadcasting/auth', 'POST', ['channel_name' => $channel, 'socket_id' => '123.456'] + $extra);
    $request->setUserResolver(static fn () => $user);

    return $request;
};

$user = static fn (string $name): User => User::query()->forceCreate(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test', 'password' => 'lab-password']);

$scenarios = [];

// ---------------------------------------------------------------- auth-denied
// The PACKAGE's own refusals, beneath the host's auth middleware: a policy that
// would allow everyone must not stand in for an authenticated user.
$scenarios['guard-no-user'] = static function (Application $app) use ($driver, $authRequest): array {
    $broadcaster = $driver($app);
    $called = 0;
    $broadcaster->channel('open.{id}', static function () use (&$called): bool {
        $called++;

        return true;
    });
    $threw = lab_throws(static fn () => $broadcaster->auth($authRequest('private-open.1', null)));

    return ['threw' => $threw, 'policy_calls' => $called];
};
$scenarios['guard-policy-denies'] = static function (Application $app) use ($driver, $authRequest, $user): array {
    $broadcaster = $driver($app);
    $broadcaster->channel('shut.{id}', static fn (): bool => false);
    $answer = null;
    $threw = lab_throws(static function () use ($broadcaster, $authRequest, $user, &$answer): void {
        $answer = $broadcaster->auth($authRequest('private-shut.1', $user('Policy Denied')));
    });

    return ['threw' => $threw, 'answer' => $answer];
};
$scenarios['guard-public-channel'] = static function (Application $app) use ($driver, $authRequest, $user): array {
    $broadcaster = $driver($app);
    $broadcaster->channel('plain', static fn (): bool => true);
    $out = [];
    foreach (['plain', 'private-encrypted-plain'] as $channel) {
        $out[$channel] = lab_throws(static fn () => $broadcaster->auth($authRequest($channel, $user('Public '.md5($channel)))));
    }

    return ['threw' => $out];
};

// -------------------------------------------------------------- auth-presence
// The identity in channel_data is the authenticated user's, whatever the request says.
$scenarios['presence-identity'] = static function (Application $app) use ($driver, $authRequest, $user, $doc): array {
    $broadcaster = $driver($app);
    $broadcaster->channel('labpresence.{id}', static fn (User $u): array => ['name' => $u->name]);
    $member = $user('Presence Member');
    $answer = $broadcaster->auth($authRequest('presence-labpresence.1', $member, ['user_id' => $doc['live']['spoofed_user_id'], 'channel_data' => '{"user_id":1}']));

    return ['answer' => $answer, 'user_id' => $member->getKey(), 'name' => $member->name, 'socket_id' => '123.456', 'channel' => 'presence-labpresence.1'];
};

// --------------------------------------------------------------- publish-wire
// One broadcast through the host's broadcaster to two channels: exactly one
// signed request, the body it signed, every channel named.
$scenarios['publish-direct'] = static function (Application $app) use ($driver, $publishing): array {
    $broadcaster = $driver($app);

    return $publishing(static fn () => $broadcaster->broadcast(['private-room.41', 'presence-lobby.41'], 'room.touched', ['revision' => 'rev-direct', 'socket' => '555.666']));
};

// ------------------------------------------------------------- publish-limits
// Refused before anything is sent: each must reach the fake server zero times.
$publisher = static fn (Application $app): Publisher => $app->make(Publisher::class);
$scenarios['limit-payload'] = static fn (Application $app): array => $publishing(static fn () => $publisher($app)->publish(['private-room.1'], 'big', ['blob' => str_repeat('x', 10001)]));
$scenarios['limit-channels'] = static fn (Application $app): array => $publishing(static fn () => $publisher($app)->publish(array_map(static fn (int $i): string => 'room-'.$i, range(1, 101)), 'many', []));
$scenarios['limit-reserved-event'] = static fn (Application $app): array => $publishing(static fn () => $publisher($app)->publish(['private-room.1'], 'pusher:subscribe', []));
$scenarios['limit-encrypted'] = static fn (Application $app): array => $publishing(static fn () => $publisher($app)->publish(['private-encrypted-room.1'], 'room.touched', []));
$scenarios['limit-duplicate'] = static fn (Application $app): array => $publishing(static fn () => $publisher($app)->publish(['room-1', 'room-1'], 'dup', []));

// ----------------------------------------------------------- failure-handling
/** The host's broadcaster for a different app id (the fake server answers per app id) or endpoint. */
$configured = static function (Application $app, array $override) use ($driver) {
    $app['config']->set('broadcasting.connections.fancy-live', ['driver' => 'fancy-live'] + $override);
    // The host resolved the connection at boot (registering its channels), so
    // a changed configuration needs a fresh driver.
    $app->make(BroadcastManager::class)->purge('fancy-live');

    return $driver($app);
};
foreach (['fail-http-500' => 'lab-500', 'fail-http-401' => 'lab-401', 'fail-redirect' => 'lab-302'] as $id => $appId) {
    $scenarios[$id] = static function (Application $app) use ($configured, $publishing, $appId): array {
        $broadcaster = $configured($app, ['app_id' => $appId]);

        return $publishing(static fn () => $broadcaster->broadcast(['private-room.1'], 'room.touched', ['revision' => 'r']));
    };
}
$scenarios['fail-unreachable'] = static function (Application $app) use ($configured, $publishing): array {
    // A loopback port nothing listens on: refused at once, so a slow answer means a retry.
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $broadcaster = $configured($app, ['endpoint' => "http://127.0.0.1:{$port}", 'timeout' => 2.0]);

    return $publishing(static fn () => $broadcaster->broadcast(['private-room.1'], 'room.touched', ['revision' => 'r']));
};
$scenarios['fail-bad-config'] = static function (Application $app) use ($cred): array {
    $out = [];
    foreach (['path' => 'https://socket.example.test/apps', 'query' => 'https://socket.example.test/?token=1', 'userinfo' => 'https://user:pass@socket.example.test',
        'scheme' => 'ftp://socket.example.test', 'ok' => 'https://socket.example.test/'] as $case => $endpoint) {
        try {
            new Config($endpoint, $cred['app_id'], $cred['key'], $cred['secret']);
            $out[$case] = null;
        } catch (LiveFailure $e) {
            $out[$case] = $e->reason;
        }
    }

    return ['reasons' => $out];
};

// -------------------------------------------------------------- secret-hygiene
// What a developer sees when they dump the configuration or the request.
$scenarios['secret-debug'] = static function (Application $app): array {
    $config = $app->make(Config::class);
    ob_start();
    var_dump($config);
    $dump = (string) ob_get_clean();
    $failure = lab_throws(static fn () => $app->make(Publisher::class)->publish(['bad channel!'], 'x', []));

    return ['var_dump' => $dump, 'print_r' => print_r($config, true), 'failure' => $failure];
};

lab_run($doc, $scenarios, 'fancy-live', 'particle-academy/fancy-live', (string) $job['out']);
