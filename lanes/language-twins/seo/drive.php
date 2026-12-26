<?php

declare(strict_types=1);

use FancySeo\Facades\FancySeo;
use FancySeo\FancySeoServiceProvider;
use FancySeo\JsonLd;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Component;

/**
 * The seo family through particle-academy/fancy-seo, in a bare Laravel app per
 * case: real routes, the real Blade component, real HTTP responses.
 * Twin of drive.mjs, whose payload names the shared input uses.
 */
$base = dirname($job->out).'/laravel';
foreach (['app', 'config', 'bootstrap/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs'] as $dir) {
    is_dir($base.'/'.$dir) || mkdir($base.'/'.$dir, 0777, true);
}

file_put_contents($base.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App'.chr(92) => 'app/']]])); // Blade asks for the app's namespace

$array = static fn (mixed $value): array => json_decode(json_encode($value ?? new stdClass), true);
$payload = static function (array $payload): array {
    $out = [];
    foreach ($payload as $key => $value) {
        $out[['siteName' => 'site_name', 'siteUrl' => 'url'][$key] ?? $key] = $value;
    }

    return $out;
};

$app = static function (stdClass $args) use ($base, $array, $payload): Application {
    // Statics the last case's app left behind.
    Facade::clearResolvedInstances();
    Component::flushCache();
    Component::forgetFactory();
    Component::forgetComponentsResolver();
    $app = Application::configure(basePath: $base)
        ->withProviders([FancySeoServiceProvider::class], withBootstrapProviders: false)
        ->withMiddleware(static fn (Middleware $middleware) => null)
        ->withExceptions(static fn (Exceptions $exceptions) => null)
        ->create();
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($args): void {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'app.debug' => true, 'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'null',
            'fancy-seo.routes.markdown' => true, 'fancy-seo.site_name' => $args->site->siteName, 'fancy-seo.url' => $args->site->siteUrl,
            'fancy-seo.llms_link' => $args->llmsTxt ?? null, 'fancy-seo.robots_txt.disallow' => $args->disallow ?? [],
        ]);
    });
    $app->make(ConsoleKernel::class)->bootstrap();

    if (isset($args->defaults)) {
        FancySeo::defaults($payload($array($args->defaults)));
    }
    foreach ($array($args->routes ?? null) as $name => $values) {
        FancySeo::route($name, static fn (array $params): array => (isset($values['title']) ? ['title' => str_replace('{name}', $params['name'] ?? '', $values['title'])] : []) + $payload($values));
    }
    FancySeo::noindexRoutes($args->noindexRoutes ?? []);

    return $app;
};
// Asked for on another host: the canonical is the configured site's.
$send = static fn (Application $app, string $path): Response => $app->make(HttpKernel::class)->handle(Request::create('https://other.example.net'.$path));

$html = static function (stdClass $args) use ($app, $array, $payload, $send): string {
    $laravel = $app($args);
    if ($args->infinite ?? false) {
        FancySeo::resolveUsing(static fn (): array => ['jsonLd' => ['@context' => 'https://schema.org', '@type' => 'Thing', 'size' => INF]]);
    }
    $route = Route::get($args->uri ?? strtok($args->path, '?'), static function () use ($args, $array, $payload): string {
        if (isset($args->seo)) {
            FancySeo::for($payload($array($args->seo)));
        }

        return Blade::render('<x-fancy-seo::head :nonce="$nonce" />', ['nonce' => $args->nonce ?? null]);
    });
    isset($args->route) && $route->name($args->route);
    $response = $send($laravel, $args->path);

    return $response->getStatusCode() === 200 ? $response->getContent() : throw $response->exception ?? new RuntimeException('status '.$response->getStatusCode());
};
$optional = static fn (array $input, string ...$named): array => array_diff_key($input, array_flip($named));

return [
    'ops' => [
        'page' => static fn (stdClass $args): array => array_values(array_filter(array_map(trim(...), explode("\n", $html($args))), static fn (string $line): bool => $line !== '')),
        // Git on Windows checks the package's template out with CRLF; the line
        // endings of the checkout are not the package's output. No case sends one.
        'page-html' => static fn (stdClass $args): string => str_replace("\r\n", "\n", $html($args)),
        'node' => static function (stdClass $args) use ($array, $optional): array {
            $in = $array($args->input);

            return match ($args->builder) {
                'website', 'organization', 'howTo', 'collectionPage' => JsonLd::{$args->builder}(...$in),
                'softwareApplication' => JsonLd::softwareApplication($in['name'], $in['url'], $optional($in, 'name', 'url')),
                'softwareSourceCode' => JsonLd::softwareSourceCode($in['name'], $in['url'], $in['codeRepository'], $optional($in, 'name', 'url', 'codeRepository')),
                'article' => JsonLd::article($in['headline'], $in['url'], $optional($in, 'headline', 'url')),
                'breadcrumbList', 'faqPage' => JsonLd::{$args->builder}($in),
            };
        },
        'get' => static function (stdClass $args) use ($app, $array, $send): array {
            $laravel = $app($args);
            if (isset($args->urls)) {
                FancySeo::sitemap(static function ($map) use ($args, $array): void {
                    foreach ($args->urls as $url) {
                        $map->add($url[0], ...$array($url[1] ?? null));
                    }
                });
            }
            if (isset($args->markdown)) {
                FancySeo::markdownUsing(static fn (string $path): ?string => $args->markdown->{$path} ?? null);
            }

            return array_map(static function (string $path) use ($laravel, $send, $args): array {
                $response = $send($laravel, $path);
                $status = $response->getStatusCode();

                return ['status' => $status] + ($status === 404 || ($args->statusOnly ?? false) ? []
                    : ['type' => explode(';', (string) $response->headers->get('content-type'))[0], 'body' => $response->getContent()]);
            }, $args->paths);
        },
        'sitemap-returned' => static function (stdClass $args) use ($app): array {
            $app($args);
            FancySeo::sitemap(static fn (): array => ['/', '/about']);

            return FancySeo::sitemapUrls();
        },
        'lint' => static function (stdClass $args) use ($app, $array, $payload): array {
            $app($args);
            foreach ($args->pages as $page) {
                Route::get($page->uri, static fn (): string => '')->name($page->route);
                FancySeo::route($page->route, $payload($array($page->seo)));
            }
            $exit = Artisan::call('fancy-seo:validate', ['--format' => 'json', '--strict' => true]);
            $findings = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['findings'];
            Artisan::call('fancy-seo:validate', ['--format' => 'junit', '--strict' => true]);

            return ['ok' => $exit === 0, 'findings' => array_map(static fn (array $f): array => [$f['route'], $f['uri'], $f['severity'], $f['message']], $findings), 'junit' => rtrim(str_replace("\r\n", "\n", Artisan::output()))];
        },
    ],
    'error' => static fn (Throwable $e): ?string => $e instanceof LogicException && str_contains($e->getMessage(), 'returned 2 URL') ? 'provider returned its URLs' : null,
];
