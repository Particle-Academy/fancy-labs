<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A clean two-route site's evidence, in the shapes the inspector
 * (inspect.mjs) and the judging gates sidecar (gates.mjs) write. Each gate test
 * breaks exactly one thing in it.
 */
final class JudgingFixtures
{
    public static function routes(): array
    {
        return ['/', '/pricing'];
    }

    public static function collection(): array
    {
        return ['served' => true, 'error' => null];
    }

    public static function inspection(): array
    {
        $pages = [];
        foreach (self::routes() as $route) {
            foreach ([375, 768, 1280] as $width) {
                $pages[] = ['route' => $route, 'width' => $width, 'checks' => [
                    'render' => ['hydrationErrors' => [], 'missing' => [], 'overflow' => false],
                    'axe' => ['serious' => [], 'other' => []],
                    'contrast' => ['violations' => []],
                    'console' => ['errors' => [], 'pageErrors' => [], 'failed' => [], 'offOrigin' => [], 'dialogs' => []],
                    'keyboard' => ['tabbable' => 4, 'reached' => 4, 'unreached' => [], 'outOfOrder' => 0, 'trapped' => false, 'focusInvisible' => []],
                ]];
            }
        }

        return ['pages' => $pages, 'acceptance' => [
            ['id' => 'fact:/:1', 'type' => 'fact', 'pass' => true, 'detail' => 'ok'],
            ['id' => 'island:/pricing:kit:Tabs', 'type' => 'island', 'pass' => true, 'detail' => 'ok'],
        ], 'errors' => []];
    }

    public static function measures(): array
    {
        $routes = [];
        foreach (self::routes() as $route) {
            $slug = $route === '/' ? 'home' : 'pricing';
            $routes[] = [
                'route' => $route, 'slug' => $slug,
                'ssr' => ['status' => 200, 'file' => "html/{$slug}.ssr.html", 'seo' => [
                    'title' => "Title {$slug}", 'description' => "Description {$slug}", 'lang' => 'en',
                    'canonical' => "http://127.0.0.1:9{$route}", 'noindex' => false, 'h1Count' => 1, 'h1' => ["Heading {$slug}"], 'hasNav' => true,
                ]],
                'validity' => ['errors' => [], 'warnings' => 0, 'errorCount' => 0],
                'captures' => [375 => "captures/{$slug}-375.png", 768 => "captures/{$slug}-768.png", 1280 => "captures/{$slug}-1280.png"],
                'rendered' => ['file' => "html/{$slug}.html"],
                'duplicate_ids' => [], 'parse_repairs' => [],
                'landmarks' => ['header' => '<header><nav><a href="/"></a><a href="/pricing"></a></nav></header>', 'nav' => '<nav><a href="/"></a><a href="/pricing"></a></nav>', 'footer' => '<footer><p></p></footer>'],
                'links' => [['href' => '/', 'inNav' => true, 'path' => '/'], ['href' => '/pricing', 'inNav' => true, 'path' => '/pricing']],
                'images' => [], 'tokens' => [], 'headings' => [1, 2],
                'interaction' => ['rest' => "captures/{$slug}-rest.png", 'hover' => "captures/{$slug}-hover.png", 'focus' => "captures/{$slug}-focus.png"],
                'reflow' => [320 => ['scrollWidth' => 320, 'clientWidth' => 320], 375 => ['scrollWidth' => 375, 'clientWidth' => 375]],
                'vitals' => ['width' => 375, 'runs' => [['cls' => 0.01, 'lcp_ms' => 900], ['cls' => 0.02, 'lcp_ms' => 1000], ['cls' => 0.0, 'lcp_ms' => 950]], 'cls' => 0.01, 'lcp_ms' => 950],
            ];
        }

        return [
            'routes' => $routes,
            'site' => ['links' => [['path' => '/', 'status' => 200], ['path' => '/pricing', 'status' => 200]],
                'sitemap' => ['status' => 200, 'paths' => ['/', '/pricing']], 'robots' => ['status' => 200, 'body' => '']],
            'validator' => ['name' => 'html-validate', 'version' => '11.21.0', 'preset' => 'html-validate:standard'],
            'errors' => [],
        ];
    }

    public static function site(): array
    {
        $doc = static fn (string $slug): array => ['meta' => ['slug' => $slug], 'nodes' => [
            'n1' => ['id' => 'n1', 'type' => 'section', 'parent' => null, 'order' => 'a0', 'props' => ['as' => 'section'], 'style' => []],
            'n2' => ['id' => 'n2', 'type' => 'heading', 'parent' => 'n1', 'order' => 'a0', 'props' => ['content' => 'Heading', 'level' => 1], 'style' => []],
        ]];

        return ['pages' => [['route' => '/', 'title' => 'Title home', 'doc' => $doc('/')], ['route' => '/pricing', 'title' => 'Title pricing', 'doc' => $doc('/pricing')]],
            'header' => $doc('/_header'), 'footer' => $doc('/_footer'), 'notFound' => $doc('/404')];
    }

    public static function nodeTypes(): array
    {
        return ['section', 'stack', 'heading', 'text', 'link', 'button', 'image', 'list', 'card', 'kit:Tabs'];
    }
}
