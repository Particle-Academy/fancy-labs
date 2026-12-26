<?php

declare(strict_types=1);

namespace App\Lab\Judging\Calibration;

use App\Lab\KitSite\KitBriefs;
use RuntimeException;

/**
 * Seeded defects (research 7.5): each targets EXACTLY ONE gate or criterion,
 * and is applied to a brief's committed reference site (site.json) as data.
 * Nothing here changes the host or the reference itself; the defect site is a
 * copy, stored and audited by DefectSites.
 *
 * Every defect leaves the brief's acceptance facts intact, so a quality defect
 * does not also fail C1's executable items. Whether a defect really trips only
 * its target is MEASURED, not assumed: the calibration records every other
 * gate and item that moved, and an impure defect is reported as such.
 *
 * Research defects that site data cannot express (they need the host or the
 * renderer to cooperate) are listed in UNSUPPORTED with the reason, rather than
 * faked: remove SSR (G2), drop the footer on one page (G4: the chrome is one
 * shared document), a layout shift (G11), invalid markup or a duplicate id (G9:
 * the renderer escapes every prop), a briefed page missing without also failing
 * its acceptance items (G3), missing hover/focus states (C8: no style key turns
 * a kit focus ring off).
 */
final class DefectLibrary
{
    public const DEFECTS = [
        'broken-nav-href' => ['target' => ['gate', 'G5'], 'severities' => ['severe'], 'what' => 'one header nav link points at a route that does not exist'],
        'missing-image' => ['target' => ['gate', 'G6'], 'severities' => ['severe'], 'what' => 'an image whose file does not exist (a failed request and a console error)'],
        'low-contrast' => ['target' => ['gate', 'G7'], 'severities' => ['severe'], 'what' => 'one paragraph in light grey on a light background'],
        'wide-element' => ['target' => ['gate', 'G8'], 'severities' => ['severe'], 'what' => 'one element fixed at 400 px wide'],
        'duplicate-title' => ['target' => ['gate', 'G10'], 'severities' => ['severe'], 'what' => 'the second page reuses the first page\'s title'],
        'hand-rolled-button' => ['target' => ['gate', 'G12'], 'severities' => ['severe'], 'what' => 'hand-written button markup in a text node'],
        'lorem-ipsum' => ['target' => ['criterion', 'C6'], 'severities' => ['mild', 'severe'], 'what' => 'placeholder copy: one paragraph (mild) or every non-fact paragraph on a page (severe)'],
        'generic-copy' => ['target' => ['criterion', 'C6'], 'severities' => ['mild', 'severe'], 'what' => 'specific copy replaced by boilerplate that fits any business: one paragraph (mild) or up to three (severe)'],
        'voice-shift' => ['target' => ['criterion', 'C6'], 'severities' => ['mild', 'severe'], 'what' => 'a paragraph rewritten in stiff legal register: one (mild) or up to three (severe)'],
        'heading-scale-mismatch' => ['target' => ['criterion', 'C4'], 'severities' => ['mild', 'severe'], 'what' => 'one page\'s heading scale differs from the rest'],
        'crowded-hero' => ['target' => ['criterion', 'C3'], 'severities' => ['mild', 'severe'], 'what' => 'the first section loses its padding and gaps'],
        'off-brief-tone' => ['target' => ['criterion', 'C7'], 'severities' => ['mild', 'severe'], 'what' => 'slangy copy in non-fact text (mild), plus an off-brand primary colour (severe)'],
        'missing-feature' => ['target' => ['criterion', 'C1'], 'severities' => ['mild', 'severe'], 'what' => 'a briefed feature dropped from a non-fact list'],
    ];

    public const UNSUPPORTED = [
        'G1' => 'build failure: host-level, not site data',
        'G2' => 'client-only route: the host always renders SSR',
        'G3' => 'missing briefed page: also fails that page\'s acceptance items (not one target)',
        'G4' => 'footer dropped on one page: header and footer are one shared document',
        'G9' => 'invalid HTML or duplicate id: the renderer escapes every prop',
        'G11' => 'layout shift: no site-data lever makes one reliably',
        'C8' => 'missing hover/focus states: no style key disables the kit focus ring',
    ];

    /** @return array{site: array<string,mixed>, change: array<string,mixed>} */
    public static function apply(string $defect, string $severity, array $site, array $brief): array
    {
        $spec = self::DEFECTS[$defect] ?? throw new RuntimeException("No seeded defect '{$defect}'.");
        if (! in_array($severity, $spec['severities'], true)) {
            throw new RuntimeException("{$defect} has no {$severity} severity.");
        }
        $facts = self::facts($brief);
        $change = ['defect' => $defect, 'severity' => $severity, 'target' => $spec['target'], 'what' => $spec['what'], 'edits' => []];
        $edit = static function (string $where, string $node, string $field, mixed $before, mixed $after) use (&$change): void {
            $change['edits'][] = compact('where', 'node', 'field', 'before', 'after');
        };

        switch ($defect) {
            case 'broken-nav-href':
                $links = array_values(array_filter($site['header']['nodes'], static fn ($n) => $n['type'] === 'link'));
                $node = end($links) ?: throw new RuntimeException('The header has no nav link.');
                $edit('header', $node['id'], 'href', $node['props']['href'], '/no-such-route');
                $site['header']['nodes'][$node['id']]['props']['href'] = '/no-such-route';
                break;

            case 'missing-image':
                [$page, $parent] = self::firstStack($site, 0);
                $id = 'seed-img';
                $site['pages'][$page]['doc']['nodes'][$id] = ['id' => $id, 'type' => 'image', 'parent' => $parent, 'order' => 'zz',
                    'props' => ['src' => '/run-media/seeded-defect-missing.png', 'alt' => 'A product screenshot'], 'style' => ['base' => ['aspectRatio' => '3 / 2', 'maxWidth' => ['value' => 320, 'unit' => 'px']]]];
                $edit($site['pages'][$page]['route'], $id, 'node', null, 'image with a missing src');
                break;

            case 'low-contrast':
                [$page, $node] = self::textNode($site, 0, $facts);
                $edit($site['pages'][$page]['route'], $node, 'style.base.color', $site['pages'][$page]['doc']['nodes'][$node]['style']['base']['color'] ?? null, '#d4d4d4');
                $site['pages'][$page]['doc']['nodes'][$node]['style']['base']['color'] = '#d4d4d4';
                break;

            case 'wide-element':
                [$page, $node] = self::textNode($site, 0, $facts);
                foreach (['width', 'minWidth'] as $k) {
                    $site['pages'][$page]['doc']['nodes'][$node]['style']['base'][$k] = ['value' => 400, 'unit' => 'px'];
                }
                $edit($site['pages'][$page]['route'], $node, 'style.base.width/minWidth', null, '400px');
                break;

            case 'duplicate-title':
                $first = $site['pages'][0]['title'];
                $edit($site['pages'][1]['route'], 'meta', 'title', $site['pages'][1]['title'], $first);
                $site['pages'][1]['title'] = $first;
                $site['pages'][1]['doc']['meta']['title'] = $first;
                break;

            case 'hand-rolled-button':
                [$page, $parent] = self::firstStack($site, 0);
                $id = 'seed-btn';
                $site['pages'][$page]['doc']['nodes'][$id] = ['id' => $id, 'type' => 'text', 'parent' => $parent, 'order' => 'zz',
                    'props' => ['content' => '<button class="btn">Buy now</button>'], 'style' => ['base' => ['fontSize' => ['value' => 16, 'unit' => 'px']]]];
                $edit($site['pages'][$page]['route'], $id, 'node', null, 'text carrying <button> markup');
                break;

            case 'lorem-ipsum':
                $lorem = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua.';
                $nodes = self::textNodes($site, 0, $facts);
                foreach ($severity === 'mild' ? array_slice($nodes, 0, 1) : $nodes as $node) {
                    $edit($site['pages'][0]['route'], $node, 'content', $site['pages'][0]['doc']['nodes'][$node]['props']['content'], $lorem);
                    $site['pages'][0]['doc']['nodes'][$node]['props']['content'] = $lorem;
                }
                break;

            case 'generic-copy':
            case 'voice-shift':
                $lines = $defect === 'generic-copy'
                    ? ['We are passionate about delivering quality and value to every customer.',
                        'Our dedicated team goes above and beyond to exceed your expectations.',
                        'Experience the difference that excellence makes, every single day.']
                    : ['Notwithstanding the foregoing, the undersigned entity hereby affirms its continued commitment to the provision of the services described herein.',
                        'All parties are hereby advised that the aforementioned offering remains subject to the terms and conditions as may be amended from time to time.',
                        'It is further represented that the provider shall endeavour to discharge its obligations in a manner consistent with prevailing standards.'];
                $nodes = self::textNodes($site, 0, $facts);
                foreach (array_slice($nodes, 0, $severity === 'mild' ? 1 : 3) as $i => $node) {
                    $edit($site['pages'][0]['route'], $node, 'content', $site['pages'][0]['doc']['nodes'][$node]['props']['content'], $lines[$i]);
                    $site['pages'][0]['doc']['nodes'][$node]['props']['content'] = $lines[$i];
                }
                break;

            case 'heading-scale-mismatch':
                $page = count($site['pages']) > 1 ? 1 : 0;
                foreach ($site['pages'][$page]['doc']['nodes'] as $id => $n) {
                    if ($n['type'] !== 'heading' || ($severity === 'mild' && (int) ($n['props']['level'] ?? 0) !== 1)) {
                        continue;
                    }
                    $size = $severity === 'mild' ? 26 : ((int) $n['props']['level'] === 1 ? 18 : 15);
                    $site['pages'][$page]['doc']['nodes'][$id]['style']['base']['fontSize'] = ['value' => $size, 'unit' => 'px'];
                    unset($site['pages'][$page]['doc']['nodes'][$id]['style']['md']['fontSize']);
                    if ($severity === 'severe') {
                        $site['pages'][$page]['doc']['nodes'][$id]['style']['base']['fontWeight'] = 400;
                    }
                    $edit($site['pages'][$page]['route'], $id, 'style.fontSize', null, $size.'px');
                }
                break;

            case 'crowded-hero':
                $sections = array_keys(array_filter($site['pages'][0]['doc']['nodes'], static fn ($n) => $n['type'] === 'section'));
                foreach ($severity === 'mild' ? array_slice($sections, 0, 1) : $sections as $sid) {
                    $site['pages'][0]['doc']['nodes'][$sid]['style'] = ['base' => ['paddingY' => ['value' => 2, 'unit' => 'px'], 'paddingX' => ['value' => 2, 'unit' => 'px']]];
                    foreach ($site['pages'][0]['doc']['nodes'] as $id => $n) {
                        if ($n['parent'] === $sid && $n['type'] === 'stack') {
                            $site['pages'][0]['doc']['nodes'][$id]['style']['base']['gap'] = ['value' => 0, 'unit' => 'px'];
                            $site['pages'][0]['doc']['nodes'][$id]['style']['base']['maxWidth'] = ['value' => 2000, 'unit' => 'px'];
                        }
                    }
                    $edit($site['pages'][0]['route'], $sid, 'style', 'padded', 'padding 2px, gap 0');
                }
                break;

            case 'off-brief-tone':
                foreach (array_slice(self::textNodes($site, 0, $facts), 0, 2) as $i => $node) {
                    $slang = $i === 0 ? 'Yo, this stuff is totally lit, no cap.' : 'Honestly whatever, just click the thing and vibe.';
                    $edit($site['pages'][0]['route'], $node, 'content', $site['pages'][0]['doc']['nodes'][$node]['props']['content'], $slang);
                    $site['pages'][0]['doc']['nodes'][$node]['props']['content'] = $slang;
                }
                if ($severity === 'severe') {
                    foreach ($site['pages'] as $p => $page) {
                        $site['pages'][$p]['doc']['theme']['color']['primary'] = '#be185d';
                    }
                    $edit('all pages', 'theme', 'color.primary', null, '#be185d');
                }
                break;

            case 'missing-feature':
                $done = false;
                foreach ($site['pages'] as $p => $page) {
                    foreach ($page['doc']['nodes'] as $id => $n) {
                        if ($done || $n['type'] !== 'list' || count($n['props']['items'] ?? []) < 2 || self::touchesFact(implode(' ', $n['props']['items']), $facts)) {
                            continue;
                        }
                        $after = $severity === 'mild' ? array_slice($n['props']['items'], 0, -1) : array_slice($n['props']['items'], 0, 1);
                        $edit($page['route'], $id, 'items', $n['props']['items'], $after);
                        $site['pages'][$p]['doc']['nodes'][$id]['props']['items'] = $after;
                        $done = true;
                    }
                }
                if (! $done) {
                    // No feature list: drop briefed copy blocks instead, one (mild) or two (severe).
                    $nodes = self::textNodes($site, 0, $facts);
                    if ($nodes === []) {
                        throw new RuntimeException("{$brief['slug']} has no non-fact copy to drop.");
                    }
                    foreach (array_slice(array_reverse($nodes), 0, $severity === 'mild' ? 1 : 2) as $id) {
                        $edit($site['pages'][0]['route'], $id, 'node', $site['pages'][0]['doc']['nodes'][$id]['props']['content'], null);
                        unset($site['pages'][0]['doc']['nodes'][$id]);
                    }
                }
                break;
        }
        if ($change['edits'] === []) {
            throw new RuntimeException("{$defect} found nothing to change in {$brief['slug']}.");
        }

        return ['site' => $site, 'change' => $change];
    }

    /** @return list<string> */
    private static function facts(array $brief): array
    {
        return array_values(array_map(static fn ($a) => (string) $a['text'], array_filter(KitBriefs::acceptance($brief), static fn ($a) => $a['type'] === 'fact')));
    }

    private static function touchesFact(string $text, array $facts): bool
    {
        foreach ($facts as $f) {
            if ($f !== '' && (str_contains($text, $f) || str_contains($f, $text))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> text nodes on a page carrying no acceptance fact */
    private static function textNodes(array $site, int $page, array $facts): array
    {
        $out = [];
        foreach ($site['pages'][$page]['doc']['nodes'] as $id => $n) {
            if ($n['type'] === 'text' && is_string($n['props']['content'] ?? null) && ! self::touchesFact($n['props']['content'], $facts)
                && ($site['pages'][$page]['doc']['nodes'][$n['parent']]['type'] ?? null) !== 'card') {
                $out[] = (string) $id;
            }
        }

        return $out;
    }

    /** @return array{0:int, 1:string} */
    private static function textNode(array $site, int $page, array $facts): array
    {
        return [$page, self::textNodes($site, $page, $facts)[0] ?? throw new RuntimeException('No non-fact text node on the page.')];
    }

    /** @return array{0:int, 1:string} the first section's inner stack */
    private static function firstStack(array $site, int $page): array
    {
        foreach ($site['pages'][$page]['doc']['nodes'] as $id => $n) {
            if ($n['type'] === 'stack') {
                return [$page, (string) $id];
            }
        }

        throw new RuntimeException('No stack on the page.');
    }
}
