<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/**
 * `every-component-kit-v1`: a site that places EVERY kit island at least once (owner,
 * 2026-11-13: "the charlotte lab should be able to build a website using every
 * single component that is in the kit"), plus every chart kind CC-fancy-0035
 * approved: react-fancy Chart's eight kinds and the echart node.
 *
 * The reference site is built from the kit catalogue itself (KitCatalogue):
 * one page per group of families, each island under a heading naming it, with
 * its catalogue example as props, and child nodes for a container island. So a
 * component added to the catalogue is on the reference site the day the lab's
 * copy is refreshed, and one that is never placed cannot hide: the acceptance
 * lists every catalogue type, and KitCatalogueBriefTest fails if a type is on no
 * page.
 *
 * Acceptance: per page a `catalogue` item (every island mounted at 375, 768 and
 * 1280 px, no console error, no overflow, axe clean) and the page heading as a
 * fact. The brief's text is what charlotte is asked to build in a model lane.
 */
final class KitCatalogueBrief
{
    public const SLUG = 'every-component-kit-v1';

    /** route => [title, families] in page order. */
    public const PAGES = [
        '/' => ['Display', ['react-fancy-display']],
        '/forms' => ['Forms', ['react-fancy-forms']],
        '/layout' => ['Layout and navigation', ['react-fancy-layout', 'react-fancy-nav']],
        '/overlays' => ['Overlays and app chrome', ['react-fancy-overlays', 'fancy-walkthrough', 'fancy-whats-new', 'fancy-app-update', 'fancy-brand-icons']],
        '/media-and-data' => ['Media and data', ['react-fancy-media', 'react-fancy-data']],
        '/charts' => ['Charts', ['react-fancy-chart', 'fancy-echarts']],
        '/documents' => ['Documents and code', ['fancy-code', 'fancy-sheets', 'fancy-slides', 'fancy-docs', 'last-word-ui', 'fancy-x-files-ui', 'fancy-diff']],
        '/canvases' => ['Canvases, motion and 3D', ['fancy-whiteboard', 'fancy-artboard', 'fancy-3d', 'fancy-3d-three', 'fancy-3d-babylon', 'fancy-motion', 'fancy-flow', 'fancy-term']],
        '/business' => ['Commerce, learning and data', ['fancy-mlm-ui', 'fancy-fun-lab-ui', 'fancy-git-ui', 'fancy-grid', 'fancy-trading-ui', 'job-board', 'classroom', 'teachers-aid-ui', 'fancy-passkeys-ui', 'fancy-captcha-ui']],
    ];

    /** react-fancy Chart's eight kinds (CC-fancy-0035), each placed once on /charts. */
    public const CHART_KINDS = ['bar', 'horizontal-bar', 'stacked-bar', 'line', 'area', 'pie', 'donut', 'sparkline'];

    /** @return array<string,mixed> */
    public static function brief(): array
    {
        $families = KitCatalogue::families();
        $placed = [];
        $pages = [];
        $catalogue = [];
        $facts = [];
        foreach (self::PAGES as $route => [$title, $groups]) {
            $types = array_values(array_filter(array_keys($families), static fn (string $t): bool => in_array($families[$t], $groups, true)));
            $sections = [[['h1', $title], ['p', 'Every kit component of this group, each under its own heading, from its catalogue example.']]];
            foreach ($types as $type) {
                $sections[] = self::section($type, $route);
                $placed[] = $type;
            }
            if ($route === '/charts') {
                $sections = [...$sections, ...self::charts()];
            }
            $pages[] = ['route' => $route, 'title' => "{$title}: the whole kit", 'description' => "Every {$title} component of the Fancy kit.", 'sections' => $sections] + ($route === '/charts' ? ['data' => ['base' => self::chartData()]] : []);
            $catalogue[$route] = $route === '/charts' ? [...$types, 'echart'] : $types;
            $facts[$route] = [$title];
        }
        $missing = array_diff(KitCatalogue::types(), $placed);
        if ($missing !== []) {
            throw new RuntimeException('every-component-kit-v1 places no '.implode(', ', $missing).': give its family a page.');
        }

        return [
            'slug' => self::SLUG,
            'base' => null,
            'set' => 'dev',
            'images' => null,
            'title' => 'Every kit component (whole kit)',
            'brief' => <<<'TXT'
Build a catalogue site for the Fancy kit: one page per group (display, forms,
layout and navigation, overlays and app chrome, media and data, charts,
documents and code, canvases, motion and 3D, and commerce, learning and data),
with the shared header and footer. Place every kit island the catalogue offers
at least once, each under a heading that names it, with props that make it show
something real. On the charts page, also show react-fancy Chart in all eight
kinds (bar, horizontal-bar, stacked-bar, line, area, pie, donut, sparkline) and
echart nodes drawing a line, a pie and a scatter chart from bound data.
Container islands (Card, Grid, Modal and the like) hold at least one child node.
TXT,
            'structural' => 'Every page: every listed kit island on the page and mounted at 375, 768 and 1280 px, with no page or console error, no horizontal overflow, no failed or off-origin request and no serious or critical axe violation.',
            'semantic' => 'Each island shows real content, not an empty state, and its heading names it.',
            'acceptance' => ['facts' => $facts, 'catalogue' => $catalogue, 'routes' => [['path' => '/no-such-page', 'status' => 404]]],
            'reference' => [
                'name' => 'Fancy kit catalogue',
                'theme' => ['primary' => '#0f766e', 'ink' => '#0f172a', 'muted' => '#475569', 'surface' => '#fbfaf7', 'line' => '#e5e7eb'],
                'consent' => false,
                'nav' => array_map(static fn (string $route): array => [self::PAGES[$route][0], $route], array_keys(self::PAGES)),
                'footer' => ['The Fancy kit, every component.'],
                'forms' => [],
                'pages' => $pages,
            ],
        ];
    }

    /** One island under a heading naming it; a container island gets a child. */
    private static function section(string $type, string $route): array
    {
        $children = KitCatalogue::holdsChildren($type) ? [['p', "Child content of {$type}."]] : [];
        $props = null;
        if ($type === 'fancy-walkthrough:Walkthrough') {
            // n3 is the page's h1: the reference builder numbers a page's nodes in order.
            $props = ['label' => 'Take the tour', 'steps' => [['target' => 'n3', 'title' => 'This page', 'body' => 'Every overlay of the kit.']]];
        }

        return [['h2', $type], ['kit', $type, $props, $children]];
    }

    /** react-fancy Chart in every kind, and echart nodes over bound data. */
    private static function charts(): array
    {
        $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
        $points = [['label' => 'Q1', 'value' => 1200], ['label' => 'Q2', 'value' => 1450], ['label' => 'Q3', 'value' => 1320], ['label' => 'Q4', 'value' => 1610]];
        $series = [['label' => 'Invoices', 'data' => [12, 15, 14, 18]], ['label' => 'Expenses', 'data' => [8, 9, 11, 10]]];
        $out = [];
        foreach (self::CHART_KINDS as $kind) {
            $props = ['kind' => $kind, 'title' => "react-fancy Chart, {$kind}"];
            $props += match ($kind) {
                'bar', 'horizontal-bar', 'pie', 'donut' => ['data' => $points],
                'sparkline' => ['values' => [3, 5, 4, 8, 6, 9]],
                default => ['labels' => $quarters, 'series' => $series],
            };
            $out[] = [['h2', "Chart: {$kind}"], ['kit', 'react-fancy:Chart', $props, []]];
        }
        $echarts = [
            ['Invoices a month', 'Invoices rose from 12 in January to 18 in April.', ['xAxis' => ['type' => 'category', 'data' => ['$bind' => 'invoices.months']], 'yAxis' => ['type' => 'value'], 'tooltip' => ['trigger' => 'axis'], 'series' => [['type' => 'line', 'smooth' => true, 'data' => ['$bind' => 'invoices.counts']]]]],
            ['Where the money goes', 'Software 45%, travel 30%, coffee 25%.', ['tooltip' => ['trigger' => 'item', 'formatter' => '{b}: {d}%'], 'series' => [['type' => 'pie', 'radius' => ['40%', '70%'], 'data' => ['$bind' => 'spend.slices']]]]],
            ['Invoice size and days to pay', 'Bigger invoices took longer to pay.', ['xAxis' => ['type' => 'value', 'name' => 'Amount'], 'yAxis' => ['type' => 'value', 'name' => 'Days'], 'series' => [['type' => 'scatter', 'data' => ['$bind' => 'payments.points']]]]],
        ];
        foreach ($echarts as [$title, $summary, $option]) {
            $out[] = [['h2', "echart: {$title}"], ['node', 'echart', ['title' => $title, 'summary' => $summary, 'option' => $option, 'height' => 280]]];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private static function chartData(): array
    {
        return [
            'invoices' => ['months' => ['Jan', 'Feb', 'Mar', 'Apr'], 'counts' => [12, 15, 14, 18]],
            'spend' => ['slices' => [['name' => 'Software', 'value' => 45], ['name' => 'Travel', 'value' => 30], ['name' => 'Coffee', 'value' => 25]]],
            'payments' => ['points' => [[120, 5], [450, 12], [900, 21], [300, 9], [1500, 30]]],
        ];
    }
}
