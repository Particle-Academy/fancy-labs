<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * cms_apply ops for a page that clears every Charlotte 0.4.0 cms_finish gate.
 *
 * Charlotte 0.4.0 made `cms_finish` refuse a page that is not ready (BREAKING,
 * its CHANGELOG): `not_ready`, with the defects, while any of `layout_missing`,
 * `link_spacing`, `responsive_layout`, `required_image_missing`,
 * `meta_description` or `unsupported_claim` remains. A fixture that finishes a
 * bare page (one `set_meta` title) is now refused, as it should be. So a
 * contract test that means "the agent finishes its draft" builds this page:
 *
 * - every stack and grid carries its `layout` (layout_missing);
 * - the two side-by-side links sit in a row stack with a gap at base
 *   (link_spacing);
 * - every content section has md styles, and the grid shows two columns at md
 *   and three at lg (responsive_layout);
 * - `meta.seo.description` is set, under 155 characters (meta_description);
 * - the copy states no price, date, year, count, phone or email, so there is
 *   no claim for the brief to support (unsupported_claim);
 * - it places no image, and the saas-landing-site lanes these tests use have no
 *   asset set, so the brief requires none (required_image_missing).
 *
 * Mirrors Charlotte's own `finishablePageOps()` fixture (tests/Pest.php in the
 * package), with copy that carries no figures.
 */
final class ReadyPageOps
{
    public const DESCRIPTION = 'Invoicing and expense tracking for small teams, in one calm workspace.';

    /** @return list<array<string, mixed>> */
    public static function ops(string $title): array
    {
        $px = static fn (int $v): array => ['value' => $v, 'unit' => 'px'];
        $node = static fn (string $id, string $type, ?string $parent, string $order, array $props = [], array $style = [], ?string $layout = null): array => ['t' => 'insert_node',
            'node' => ['id' => $id, 'type' => $type, 'parent' => $parent, 'order' => $order, 'props' => $props, 'style' => $style + ['base' => []]]
                + ($layout === null ? [] : ['layout' => $layout])];
        $section = ['base' => ['paddingY' => $px(48), 'paddingX' => $px(20)], 'md' => ['paddingY' => $px(72), 'paddingX' => $px(32)]];

        return [
            ['t' => 'set_meta', 'patch' => ['title' => $title, 'seo' => ['description' => self::DESCRIPTION]]],
            $node('hero', 'section', null, 'a0', [], $section, 'stack'),
            $node('hero-h', 'heading', 'hero', 'a0', ['content' => $title, 'level' => 1]),
            $node('hero-actions', 'stack', 'hero', 'a1', [], ['base' => ['direction' => 'row', 'wrap' => true, 'gap' => $px(16)]], 'stack'),
            $node('hero-start', 'link', 'hero-actions', 'a0', ['content' => 'Start free', 'href' => '#features']),
            $node('hero-tour', 'link', 'hero-actions', 'a1', ['content' => 'See the features', 'href' => '#features']),
            $node('features', 'section', null, 'a1', ['anchor' => 'features'], $section, 'stack'),
            $node('features-grid', 'grid', 'features', 'a0', [], ['base' => ['columns' => 1, 'gap' => $px(24)], 'md' => ['columns' => 2], 'lg' => ['columns' => 3]], 'grid'),
            $node('feature-a', 'card', 'features-grid', 'a0', [], ['base' => ['gap' => $px(12)]], 'stack'),
            $node('feature-a-t', 'text', 'feature-a', 'a0', ['content' => 'Send invoices your clients can pay online.']),
            $node('feature-b', 'card', 'features-grid', 'a1', [], ['base' => ['gap' => $px(12)]], 'stack'),
            $node('feature-b-t', 'text', 'feature-b', 'a0', ['content' => 'Snap receipts and file expenses as they happen.']),
            $node('feature-c', 'card', 'features-grid', 'a2', [], ['base' => ['gap' => $px(12)]], 'stack'),
            $node('feature-c-t', 'text', 'feature-c', 'a0', ['content' => 'See what you owe before the tax deadline arrives.']),
        ];
    }
}
