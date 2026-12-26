<?php

declare(strict_types=1);

/*
| The in-process harness every `laravel-host` driver shares
| (lanes/laravel-host/<lane>/drive.php requires it). It runs INSIDE the built
| host (cwd: the host), with the recording autoloader prepended by the runner.
|
| Each scenario boots the host's application FRESH, on its own migrated
| in-memory SQLite database (the runner forces DB_DATABASE=:memory:), with no
| transaction wrapped around it, and talks to it through the host's real HTTP
| kernel or its container, exactly as the host's own feature tests would.
|
| A driver writes OBSERVATIONS (statuses, bodies, booleans, what was thrown),
| never a verdict: App\Lab\LaravelHost\<Package>Checks judges them, so a
| capture can be re-judged without a host. A scenario that threw records
| `error`, which the checks read as a failure.
*/

use Composer\InstalledVersions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/** The host's application, booted fresh on its own migrated in-memory database. */
function lab_app(): Application
{
    /** @var Application $app */
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    $app->make(ConsoleKernel::class)->call('migrate', ['--force' => true]);

    return $app;
}

function lab_forget(Application $app): void
{
    $app->flush();
    Facade::clearResolvedInstances();
    Model::clearBootedModels();
}

/**
 * One request through the host's real HTTP kernel.
 *
 * @param  array<string,mixed>  $json
 * @param  array<string,string>  $headers
 * @return array{status:int, body:string, location:?string, type:?string, headers:array<string,string>}
 */
function lab_request(Application $app, string $method, string $uri, array $json = [], array $headers = []): array
{
    $server = ['HTTP_ACCEPT' => $headers['Accept'] ?? 'application/json', 'REMOTE_ADDR' => $headers['Remote-Addr'] ?? '127.0.0.1'];
    foreach ($headers as $name => $value) {
        if ($name !== 'Accept' && $name !== 'Remote-Addr') {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
    }
    $content = null;
    if ($json !== []) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = json_encode($json, JSON_THROW_ON_ERROR);
    }
    $request = Request::create($uri, $method, [], [], [], $server, $content);
    $kernel = $app->make(HttpKernel::class);
    /** @var Response $response */
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $body = $response->getContent();
    $flat = [];
    foreach ($response->headers->all() as $name => $values) {
        $flat[$name] = implode(', ', $values);
    }

    return ['status' => $response->getStatusCode(), 'body' => is_string($body) ? $body : '', 'location' => $response->headers->get('Location'),
        'type' => $response->headers->get('Content-Type'), 'headers' => $flat];
}

/** Sign a user in on the web guard for the requests that follow, as actingAs() does. */
function lab_act_as(Application $app, Authenticatable $user): void
{
    $app['auth']->guard('web')->setUser($user);
    $app['auth']->shouldUse('web');
}

/** Run a call, returning what it threw (class: message) or null. */
function lab_throws(callable $call): ?string
{
    try {
        $call();

        return null;
    } catch (Throwable $e) {
        return $e::class.': '.$e->getMessage();
    }
}

/**
 * Which version of the package the host loaded: Composer's record, and the
 * newest version the candidate's own CHANGELOG names.
 *
 * @return array{package:string, installed:bool, version:?string, changelog:?string}
 */
function lab_version(string $package): array
{
    $installed = InstalledVersions::isInstalled($package);
    $dir = $installed ? InstalledVersions::getInstallPath($package) : null;
    $changelog = $dir !== null ? (string) @file_get_contents($dir.'/CHANGELOG.md') : '';

    return [
        'package' => $package,
        'installed' => $installed,
        'version' => $installed ? InstalledVersions::getPrettyVersion($package) : null,
        'changelog' => preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', $changelog, $m) === 1 ? $m[1] : null,
    ];
}

/**
 * Run every scenario the script names, each on a fresh app, and write the observations.
 *
 * @param  array<string,mixed>  $doc  the script (scenarios.json)
 * @param  array<string, callable(Application):array<string,mixed>>  $scenarios
 */
function lab_run(array $doc, array $scenarios, string $repo, string $package, string $out): void
{
    $result = ['versions' => [], 'scenarios' => [], 'errors' => []];
    try {
        $result['versions'][$repo] = lab_version($package);
    } catch (Throwable $e) {
        $result['errors'][] = 'versions: '.$e::class.': '.$e->getMessage();
    }

    foreach ($doc['steps'] as $ids) {
        foreach ($ids as $id) {
            if (! isset($scenarios[$id])) {
                $result['errors'][] = "{$id}: the driver has no such scenario";

                continue;
            }
            $app = null;
            try {
                $app = lab_app();
                $result['scenarios'][$id] = $scenarios[$id]($app);
            } catch (Throwable $e) {
                $result['scenarios'][$id] = ['error' => $e::class.': '.$e->getMessage()];
            } finally {
                if ($app !== null) {
                    lab_forget($app);
                }
            }
        }
    }
    foreach (array_diff(array_keys($scenarios), array_merge(...array_values(array_map('array_values', $doc['steps'])))) as $orphan) {
        $result['errors'][] = "{$orphan}: the driver has a scenario the script does not name";
    }

    file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}
