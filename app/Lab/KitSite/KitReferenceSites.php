<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use FancyCms\Document\Ordering;
use FancyCms\Document\PageDoc;
use RuntimeException;

/**
 * The committed reference sites of the `-kit-v1` briefs, as the kit site host
 * serves them: `site.json` (App\KitSite\SiteData in the host).
 *
 * A reference is written by hand in the brief file as a short list of blocks
 * per section, and turned into real fancy-cms documents here: the same node
 * types charlotte writes, plus `kit:*` islands. It is the zero-paid lane's
 * input, so it must be built from nothing a model produced.
 *
 * | block | node |
 * |---|---|
 * | `['eyebrow', text]`, `['p', text]` | text |
 * | `['h1', text]`, `['h2', text]` | heading |
 * | `['list', items]` | list |
 * | `['cta', label, href, variant?]` | button |
 * | `['link', label, href]` | link |
 * | `['image', handle]` | image from the brief's asset set |
 * | `['quote', text, by]` | card with the quote and its attribution |
 * | `['island', type, props]` | `kit:*` island; any `asset` handle in its props becomes `src` + `alt` |
 * | `['node', type, props, style?]` | a native data node (chart, kpi, table, leaderboard, input): props as written, bindings included |
 * | `['row', blocks]` | a wrapping row of blocks (KPI tiles, a page's inputs) |
 *
 * A page may carry `data`, its host data context: `base`, and per input value
 * the top-level keys that value replaces (`byInput.<name>.<value>`). The host
 * serves it to the page's bindings and answers its inputs' re-requests
 * (resources/kit-site/host/app/KitSite/SiteData::context).
 */
final class KitReferenceSites
{
    /** Every island type the host's registry renders (resources/kit-site/host/resources/js/kit/islands.tsx). */
    public const ISLANDS = [
        'kit:Tabs', 'kit:Accordion', 'kit:Table', 'kit:Carousel', 'kit:Chart', 'kit:Map', 'kit:Calendar',
        'kit:CommandPalette', 'kit:Gallery', 'kit:Video', 'kit:Code', 'kit:QR', 'kit:Form',
        'kit:Reactions', 'kit:Comments',
    ];

    /**
     * fancy-cms's native data nodes: the infographic kit and page inputs. Named
     * here, not read from PageDoc::NODE_TYPES, because the lab's own fancy-cms
     * may be a release older than the candidate the kit host renders with.
     */
    public const DATA_NODES = ['chart', 'echart', 'kpi', 'table', 'leaderboard', 'input'];

    /** The node types a kit site may use: charlotte's native set, the host's kit:* islands and every kit catalogue island. */
    public static function nodeTypes(): array
    {
        return array_values(array_unique([...array_values(array_diff(PageDoc::NODE_TYPES, ['richtext'])), ...self::DATA_NODES, 'echart', ...self::ISLANDS, ...KitCatalogue::types()]));
    }

    /**
     * @param  array<string,mixed>  $brief
     * @return array<string,mixed>
     */
    public static function site(array $brief): array
    {
        $ref = $brief['reference'];
        $builder = new self($brief, (array) $ref['theme']);
        $pages = [];

        foreach ($ref['pages'] as $page) {
            $pages[] = [
                'route' => $page['route'],
                'title' => $page['title'],
                'description' => $page['description'],
                'doc' => $builder->page($page),
            ] + (isset($page['data']) ? ['data' => $page['data']] : []);
        }

        return [
            'name' => $ref['name'],
            'summary' => $ref['summary'] ?? $pages[0]['description'],
            'consent' => (bool) $ref['consent'],
            'islands' => [...self::ISLANDS, ...KitCatalogue::types()],
            'header' => $builder->header((string) $ref['name'], $ref['nav']),
            'footer' => $builder->footer($ref['footer']),
            'notFound' => $builder->page(['route' => '/404', 'title' => 'Page not found', 'description' => 'This page does not exist.', 'sections' => [
                [['h1', 'Page not found'], ['p', 'There is no page at this address.'], ['link', 'Go to the home page', '/']],
            ]]),
            'forms' => (object) $ref['forms'],
            'pages' => $pages,
            'media' => $builder->media,
        ];
    }

    /** Everything a document says, for checking a fact is in it. */
    public static function text(array $doc): string
    {
        $out = [];
        foreach ($doc['nodes'] as $node) {
            array_walk_recursive($node['props'], static function (mixed $v, string|int $k) use (&$out): void {
                if (is_string($v) && ! in_array($k, ['href', 'src', 'as', 'variant', 'form', 'chartType', 'language', 'asset'], true)) {
                    $out[] = $v;
                }
            });
        }

        return implode("\n", $out);
    }

    /** @return list<string> the island types a document uses */
    public static function islands(array $doc): array
    {
        return array_values(array_unique(array_column(array_filter($doc['nodes'], static fn (array $n): bool => ($n['island'] ?? false) === true), 'type')));
    }

    // ------------------------------------------------------------------ builder

    /** @var array<string,string> run-media file name => source path */
    public array $media = [];

    /** @var array<string, array{file:string, path:string, alt:string, width:int, height:int}> */
    private array $assets = [];

    private int $seq = 0;

    /** @param array<string,string> $theme */
    private function __construct(private readonly array $brief, private readonly array $theme)
    {
        if (($brief['images'] ?? null) === null) {
            return;
        }

        $dir = database_path('data/site-assets/v1/'.$brief['images']);
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($manifest['assets'] as $asset) {
            $variant = $asset['variants'][0];
            $this->assets[$asset['handle']] = ['file' => $variant['file'], 'path' => $dir.'/'.$variant['file'],
                'alt' => $asset['alt'], 'width' => $variant['width'], 'height' => $variant['height']];
        }
    }

    private function page(array $page): array
    {
        $this->seq = 0;
        $nodes = [];
        $prev = null;

        foreach ($page['sections'] as $i => $blocks) {
            $section = $this->id();
            $prev = Ordering::keyBetween($prev, null);
            $nodes[$section] = $this->node($section, 'section', null, $prev, ['as' => 'section'], [
                'base' => ['background' => $i % 2 === 0 ? 'var(--cms-color-surface)' : '#ffffff', 'paddingY' => self::px(40), 'paddingX' => self::px(20)],
                'md' => ['paddingY' => self::px(64), 'paddingX' => self::px(32)],
            ]);
            $inner = $this->id();
            $nodes[$inner] = $this->node($inner, 'stack', $section, 'a0', [], ['base' => ['maxWidth' => self::px(1040), 'marginX' => 'auto', 'gap' => self::px(16)]], 'stack');

            $order = null;
            foreach ($blocks as $block) {
                $order = Ordering::keyBetween($order, null);
                foreach ($this->block($block, $inner, $order) as $id => $node) {
                    $nodes[$id] = $node;
                }
            }
        }

        return $this->doc((string) $page['route'], (string) $page['title'], (string) $page['description'], $nodes);
    }

    /** @param list<array{0:string,1:string}> $nav */
    private function header(string $name, array $nav): array
    {
        $this->seq = 0;
        $n = [];
        $n['hdr'] = $this->node('hdr', 'section', null, 'a0', ['as' => 'header'], [
            'base' => ['background' => '#ffffff', 'paddingY' => self::px(12), 'paddingX' => self::px(20), 'border' => '1px solid var(--cms-color-line)'],
        ]);
        $n['hdr-c'] = $this->node('hdr-c', 'stack', 'hdr', 'a0', [], [
            'base' => ['maxWidth' => self::px(1040), 'marginX' => 'auto', 'gap' => self::px(8), 'direction' => 'column'],
            'md' => ['direction' => 'row', 'justify' => 'between', 'align' => 'center'],
        ], 'stack');
        $n['brand'] = $this->node('brand', 'text', 'hdr-c', 'a0', ['content' => $name], ['base' => ['fontWeight' => 700, 'fontSize' => self::px(20), 'color' => 'var(--cms-color-primary)']]);
        $n['nav'] = $this->node('nav', 'stack', 'hdr-c', 'a1', ['as' => 'nav'], ['base' => ['direction' => 'row', 'wrap' => true, 'gap' => self::px(4)]], 'stack');
        $order = null;
        foreach ($nav as $i => [$label, $href]) {
            $order = Ordering::keyBetween($order, null);
            $n['nav-'.$i] = $this->node('nav-'.$i, 'link', 'nav', $order, ['content' => $label, 'href' => $href], [
                'base' => ['fontSize' => self::px(16), 'fontWeight' => 600, 'color' => 'var(--cms-color-ink)', 'paddingY' => self::px(10), 'paddingX' => self::px(10), 'minHeight' => self::px(44)],
            ]);
        }

        return $this->doc('/_header', $name, $name, $n);
    }

    /** @param list<string> $lines */
    private function footer(array $lines): array
    {
        $n = [];
        $n['ftr'] = $this->node('ftr', 'section', null, 'a0', ['as' => 'footer'], [
            'base' => ['background' => 'var(--cms-color-ink)', 'color' => '#ffffff', 'paddingY' => self::px(32), 'paddingX' => self::px(20)],
        ]);
        $n['ftr-c'] = $this->node('ftr-c', 'stack', 'ftr', 'a0', [], ['base' => ['maxWidth' => self::px(1040), 'marginX' => 'auto', 'gap' => self::px(8)]], 'stack');
        $order = null;
        foreach ($lines as $i => $line) {
            $order = Ordering::keyBetween($order, null);
            $n['ftr-'.$i] = $this->node('ftr-'.$i, 'text', 'ftr-c', $order, ['content' => $line], ['base' => ['fontSize' => self::px(15), 'color' => '#ffffff']]);
        }

        return $this->doc('/_footer', 'Footer', 'Footer', $n);
    }

    /** @return array<string, array<string,mixed>> */
    private function block(array $block, string $parent, string $order): array
    {
        $kind = $block[0];
        $id = $this->id();
        $muted = ['base' => ['fontSize' => self::px(18), 'lineHeight' => 1.6, 'color' => 'var(--cms-color-ink)']];

        return match ($kind) {
            'eyebrow' => [$id => $this->node($id, 'text', $parent, $order, ['content' => $block[1]], ['base' => [
                'fontSize' => self::px(14), 'fontWeight' => 700, 'textTransform' => 'uppercase', 'letterSpacing' => ['value' => 0.06, 'unit' => 'rem'], 'color' => 'var(--cms-color-primary)']])],
            'h1' => [$id => $this->node($id, 'heading', $parent, $order, ['content' => $block[1], 'level' => 1], [
                'base' => ['fontSize' => self::px(36), 'lineHeight' => 1.15, 'fontWeight' => 700, 'color' => 'var(--cms-color-ink)'], 'md' => ['fontSize' => self::px(52)]])],
            'h2' => [$id => $this->node($id, 'heading', $parent, $order, ['content' => $block[1], 'level' => 2], [
                'base' => ['fontSize' => self::px(26), 'lineHeight' => 1.2, 'fontWeight' => 700, 'color' => 'var(--cms-color-ink)'], 'md' => ['fontSize' => self::px(32)]])],
            'p' => [$id => $this->node($id, 'text', $parent, $order, ['content' => $block[1]], $muted)],
            'list' => [$id => $this->node($id, 'list', $parent, $order, ['items' => array_values($block[1])], $muted)],
            'cta' => [$id => $this->node($id, 'button', $parent, $order, ['label' => $block[1], 'href' => $block[2], 'variant' => $block[3] ?? 'primary'], ['base' => [
                'paddingY' => self::px(14), 'paddingX' => self::px(22), 'radius' => self::px(8), 'fontSize' => self::px(16), 'fontWeight' => 600,
                'background' => ($block[3] ?? 'primary') === 'primary' ? 'var(--cms-color-primary)' : '#ffffff',
                'color' => ($block[3] ?? 'primary') === 'primary' ? '#ffffff' : 'var(--cms-color-primary)',
                'border' => '1px solid var(--cms-color-primary)', 'textAlign' => 'center', 'maxWidth' => self::px(360)]])],
            'link' => [$id => $this->node($id, 'link', $parent, $order, ['content' => $block[1], 'href' => $block[2]], ['base' => [
                'fontSize' => self::px(17), 'fontWeight' => 600, 'color' => 'var(--cms-color-primary)', 'paddingY' => self::px(10), 'minHeight' => self::px(44)]])],
            'image' => [$id => $this->node($id, 'image', $parent, $order, ['src' => $this->asset((string) $block[1])['src'], 'alt' => $this->asset((string) $block[1])['alt']], [
                'base' => ['aspectRatio' => '3 / 2', 'maxWidth' => self::px(640), 'radius' => self::px(12), 'overflow' => 'hidden']])],
            'quote' => $this->quote($id, $parent, $order, (string) $block[1], (string) $block[2]),
            'island' => [$id => $this->node($id, (string) $block[1], $parent, $order, $this->islandProps((array) ($block[2] ?? [])), ['base' => ['maxWidth' => self::px(1040)]]) + ['island' => true]],
            'node' => in_array($block[1], self::DATA_NODES, true)
                ? [$id => $this->node($id, (string) $block[1], $parent, $order, (array) $block[2], (array) ($block[3] ?? ['base' => ['maxWidth' => self::px(1040)]]))]
                : throw new RuntimeException("'{$block[1]}' is not a native data node in {$this->brief['slug']}."),
            'row' => $this->row($id, $parent, $order, (array) $block[1]),
            'kit' => $this->kit($id, $parent, $order, (string) $block[1], $block[2] ?? null, (array) ($block[3] ?? [])),
            default => throw new RuntimeException("Unknown reference block '{$kind}' in {$this->brief['slug']}."),
        };
    }

    /** @return array<string, array<string,mixed>> */
    private function row(string $id, string $parent, string $order, array $blocks): array
    {
        $nodes = [$id => $this->node($id, 'stack', $parent, $order, [], ['base' => ['direction' => 'row', 'wrap' => true, 'gap' => self::px(16), 'align' => 'start']], 'stack')];
        $inner = null;
        foreach ($blocks as $block) {
            $inner = Ordering::keyBetween($inner, null);
            $nodes += $this->block($block, $id, $inner);
        }

        return $nodes;
    }

    /**
     * A kit catalogue island (`react-fancy:Tabs`): its props are the catalogue's
     * example unless the block gives its own, and a container island's child
     * blocks become its child nodes.
     *
     * @return array<string, array<string,mixed>>
     */
    private function kit(string $id, string $parent, string $order, string $type, ?array $props, array $children): array
    {
        $props ??= KitCatalogue::example($type);
        $nodes = [$id => $this->node($id, $type, $parent, $order, $props, ['base' => ['maxWidth' => self::px(1040)]]) + ['island' => true]];
        $inner = null;
        foreach ($children as $block) {
            $inner = Ordering::keyBetween($inner, null);
            $nodes += $this->block($block, $id, $inner);
        }

        return $nodes;
    }

    private function quote(string $id, string $parent, string $order, string $text, string $by): array
    {
        $q = $this->id();
        $a = $this->id();

        return [
            $id => $this->node($id, 'card', $parent, $order, ['as' => 'aside'], ['base' => ['padding' => self::px(24), 'radius' => self::px(12), 'background' => '#ffffff', 'border' => '1px solid var(--cms-color-line)', 'gap' => self::px(8)]], 'stack'),
            $q => $this->node($q, 'text', $id, 'a0', ['content' => '"'.$text.'"'], ['base' => ['fontSize' => self::px(22), 'lineHeight' => 1.4, 'color' => 'var(--cms-color-ink)']]),
            $a => $this->node($a, 'text', $id, 'a1', ['content' => $by], ['base' => ['fontSize' => self::px(16), 'color' => 'var(--cms-color-muted)']]),
        ];
    }

    private function islandProps(array $props): array
    {
        $resolve = function (mixed $value) use (&$resolve): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (is_string($value['asset'] ?? null)) {
                $asset = $this->asset($value['asset']);
                unset($value['asset']);
                $value += ['src' => $asset['src'], 'alt' => $asset['alt'], 'image' => $asset['src']];
            }

            return array_map($resolve, $value);
        };

        return $resolve($props);
    }

    /** @return array{src:string, alt:string} */
    private function asset(string $handle): array
    {
        $asset = $this->assets[$handle] ?? throw new RuntimeException("{$this->brief['slug']} names image '{$handle}', which its asset set does not have.");
        $this->media[$asset['file']] = $asset['path'];

        return ['src' => '/run-media/'.$asset['file'], 'alt' => $asset['alt']];
    }

    private function doc(string $slug, string $title, string $description, array $nodes): array
    {
        return [
            'id' => 'kit-'.$this->brief['slug'].'-'.trim(str_replace('/', '-', $slug), '-'),
            'seq' => count($nodes),
            'meta' => ['title' => $title, 'slug' => $slug, 'scrollMode' => 'smooth', 'seo' => ['description' => $description]],
            'theme' => ['name' => $this->brief['slug'], 'color' => $this->theme, 'font' => ['body' => 'Instrument Sans, system-ui, sans-serif']],
            'breakpoints' => ['base', 'md', 'lg'],
            'nodes' => $nodes,
        ];
    }

    private function node(string $id, string $type, ?string $parent, string $order, array $props, array $style, ?string $layout = null): array
    {
        $node = ['id' => $id, 'type' => $type, 'parent' => $parent, 'order' => $order, 'props' => $props, 'style' => $style];
        if ($layout !== null) {
            $node['layout'] = $layout;
        }

        return $node;
    }

    private function id(): string
    {
        return 'n'.(++$this->seq);
    }

    private static function px(int|float $v): array
    {
        return ['value' => $v, 'unit' => 'px'];
    }
}
