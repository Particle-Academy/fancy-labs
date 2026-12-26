<?php

declare(strict_types=1);

/*
| The fancy-seo benchmark's in-process driver: what needs the host's
| container, a configuration the served host does not run with, or the
| package's own route without the web server in front of it, run INSIDE the
| built host.
|
|   php -d auto_prepend_file=resources/kit-site/record-classes.php \
|       lanes/laravel-host/fancy-seo/drive.php <job.json>           (cwd: the host)
|
| Observations only; FancySeoChecks judges them.
*/

use FancySeo\FancySeo;
use FancySeo\SitemapBuilder;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';

/** A FancySeo the host has registered nothing on, installed as the request's instance. */
$bare = static function (Application $app): FancySeo {
    $app->forgetScopedInstances();
    $seo = new FancySeo;
    $app->instance(FancySeo::class, $seo);

    return $seo;
};

/** @return array{threw:?string, urls:?list<string>} */
$urls = static function (callable $provider): array {
    $seo = new FancySeo;
    $seo->sitemap(Closure::fromCallable($provider));
    $got = null;
    $threw = lab_throws(static function () use ($seo, &$got): void {
        $got = array_column($seo->sitemapUrls(), 'loc');
    });

    return ['threw' => $threw, 'urls' => $got];
};

$scenarios = [];

// ----------------------------------------------------------- sitemap-contract
// 0.6.0: a provider that RETURNS its URLs instead of adding them must fail
// loudly; the idiomatic chain, an empty provider and a sloppy one must not.
$scenarios['contract-returns-list'] = static fn (Application $app): array => $urls(static fn () => ['/a', '/b']);
$scenarios['contract-returns-builder'] = static fn (Application $app): array => $urls(static fn (SitemapBuilder $map) => $map->add('/x'));
$scenarios['contract-adds-nothing'] = static fn (Application $app): array => $urls(static function (SitemapBuilder $map): void {});
$scenarios['contract-adds-and-returns'] = static fn (Application $app): array => $urls(static function (SitemapBuilder $map): array {
    $map->add('/y');

    return ['/z'];
});
// The same mistake through the served route: a loud 500, not a 200 empty urlset.
$scenarios['contract-served'] = static function (Application $app) use ($bare): array {
    $bare($app)->sitemap(static fn () => ['/a', '/b']);
    $r = lab_request($app, 'GET', '/sitemap.xml', [], ['Accept' => 'application/xml']);

    return ['status' => $r['status'], 'body' => substr($r['body'], 0, 600)];
};

// --------------------------------------------------------------------- robots
// The package's own /robots.txt, through the host's kernel (the served host
// answers the starter kit's static file instead; live.php records that).
$scenarios['robots-kernel'] = static function (Application $app): array {
    $r = lab_request($app, 'GET', '/robots.txt', [], ['Accept' => 'text/plain']);

    return ['status' => $r['status'], 'type' => $r['type'], 'body' => $r['body'], 'base' => rtrim((string) config('fancy-seo.url'), '/')];
};

// ----------------------------------------------------------------------- llms
// With no llms builder registered: both files are 404, and robots.txt no longer
// points crawlers at an index that does not exist.
$scenarios['llms-unregistered'] = static function (Application $app) use ($bare): array {
    $bare($app);
    $out = [];
    foreach (['llms' => '/llms.txt', 'llms_full' => '/llms-full.txt', 'robots' => '/robots.txt'] as $key => $path) {
        $r = lab_request($app, 'GET', $path, [], ['Accept' => 'text/plain']);
        $out[$key] = ['status' => $r['status'], 'type' => $r['type'], 'body' => substr($r['body'], 0, 2000)];
    }

    return $out;
};

// ----------------------------------------------------------------- well-known
$scenarios['security-no-contact'] = static function (Application $app): array {
    $app['config']->set('fancy-seo.security_txt.contact', null);
    $out = [];
    foreach (['well_known' => '/.well-known/security.txt', 'root' => '/security.txt'] as $key => $path) {
        $out[$key] = lab_request($app, 'GET', $path, [], ['Accept' => 'text/plain'])['status'];
    }

    return $out;
};

// ------------------------------------------------------------------- markdown
$scenarios['markdown-unregistered'] = static function (Application $app) use ($bare, $doc): array {
    $bare($app);
    $r = lab_request($app, 'GET', '/lab-seo/guides/'.$doc['live']['pages'][0]['slug'].'.md', [], ['Accept' => 'text/markdown']);

    return ['status' => $r['status']];
};

// ------------------------------------------------------------------- validate
// The linter over the host's real route table, with planted defects beside the
// host's clean layered page and a noindex route that must be skipped.
$scenarios['validate-json'] = static function (Application $app): array {
    $seo = $app->make(FancySeo::class);
    $planted = [
        'lab.validate.relative' => ['title' => 'Relative canonical page', 'description' => str_repeat('A page whose canonical is relative. ', 2), 'canonical' => '/relative-only'],
        'lab.validate.dup-one' => ['title' => 'Duplicated validate title', 'description' => str_repeat('The first of two pages with one title. ', 2)],
        'lab.validate.dup-two' => ['title' => 'Duplicated validate title', 'description' => str_repeat('The second of two pages with one title. ', 2)],
        'lab.validate.notitle' => ['title' => '', 'description' => str_repeat('A page with an empty title on purpose. ', 2)],
        'lab.validate.badld' => ['title' => 'Malformed JSON-LD page', 'description' => str_repeat('A page whose structured data has no type. ', 2), 'jsonLd' => [['name' => 'no type']]],
        'lab.admin.validate-hidden' => ['title' => '', 'description' => ''],
    ];
    foreach ($planted as $name => $payload) {
        Route::get('/'.str_replace('.', '-', $name), static fn () => 'planted')->name($name);
        $seo->route($name, $payload);
    }
    $kernel = $app->make(ConsoleKernel::class);
    $exit = $kernel->call('fancy-seo:validate', ['--format' => 'json']);
    $report = json_decode(trim($kernel->output()), true);
    $mine = array_values(array_filter((array) ($report['findings'] ?? []), static fn (array $f): bool => str_starts_with((string) $f['route'], 'lab.')));

    return ['exit' => $exit, 'parsed' => is_array($report), 'findings' => $mine, 'summary' => $report['summary'] ?? null];
};

lab_run($doc, $scenarios, 'fancy-seo', 'particle-academy/fancy-seo', (string) $job['out']);
