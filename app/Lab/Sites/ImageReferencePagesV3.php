<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** Version 3 retains earlier factories and uses only the approved image pool. */
final class ImageReferencePagesV3
{
    public const REFERENCES = ['premium-v3', 'plain-v3', 'mobile-overflow-v3', 'low-contrast-v3',
        'invented-fact-v3', 'missing-fact-v3', 'broken-hierarchy-v3', 'missing-alt-v3'];

    public static function document(string $reference): array
    {
        if (! in_array($reference, self::REFERENCES, true)) {
            throw new SiteRefused('reference_missing');
        }

        return match ($reference) {
            'premium-v3' => self::premium(),
            'plain-v3' => self::plain(),
            default => self::specimens()[substr($reference, 0, -3)]['doc'],
        };
    }

    public static function premium(): array
    {
        $doc = RefinedReferencePages::premium();
        $doc['theme']['font']['body'] = ['family' => 'Inter', 'source' => 'bundled', 'weights' => [400, 600, 700], 'styles' => ['normal']];
        $doc['theme']['font']['quote'] = ['family' => 'Source Serif 4', 'source' => 'google', 'weights' => [400], 'styles' => ['normal']];
        $doc['nodes']['quote']['style']['base']['fontFamily'] = 'var(--cms-font-quote)';
        $n = &$doc['nodes'];
        $doc['theme']['color']['muted'] = '#334155';

        // Each signup link has a useful, native accessible name, without ignored aria props.
        $n['nav-trial']['props']['label'] = 'Start free trial';
        $n['nav-trial']['style']['base'] = ['fontSize' => self::px(14), 'lineHeight' => 1.5,
            'paddingY' => self::px(12), 'paddingX' => self::px(16), 'minHeight' => self::px(44),
            'radius' => self::px(8), 'background' => 'var(--cms-color-primary)', 'color' => '#ffffff'];
        $n['nav-pricing']['style']['base']['hidden'] = true;
        $n['nav-pricing']['style']['md'] = ['hidden' => false];
        $n['solo-cta']['props']['label'] = 'Start your free trial with Solo';
        $n['studio-cta']['props']['label'] = 'Start your free trial with Studio';
        foreach (['solo-cta', 'studio-cta'] as $id) {
            $n[$id]['style']['md'] = ['paddingX' => self::px(12)];
            $n[$id]['style']['lg'] = ['paddingX' => self::px(24)];
        }

        // Three desktop headline lines, breathing room above the actions, equal hero columns.
        $n['title']['style']['md']['fontSize'] = self::px(52);
        $n['title']['style']['lg']['fontSize'] = self::px(42);
        $n['title']['style']['base']['lineHeight'] = 1.12;
        $n['hero-g']['style']['lg'] = ['columns' => 2, 'gap' => self::px(48), 'align' => 'stretch'];
        $n['hero-copy']['style']['base']['gap'] = self::px(24);
        $n['hero-copy']['style']['lg'] = ['justify' => 'center'];
        $n['hero-actions'] = self::node('hero-actions', 'stack', 'hero-copy', 'a3', [],
            ['gap' => self::px(12), 'marginY' => self::px(8)]);
        $n['ctas']['parent'] = 'hero-actions';
        $n['ctas']['order'] = 'a0';
        $n['ctas']['style']['base']['align'] = 'start';
        $n['ctas']['style']['md']['align'] = 'center';
        $n['cta']['constraints'] = ['base' => ['width' => 'fill'], 'md' => ['width' => 'hug']];
        $n['trial-note']['parent'] = 'hero-actions';
        $n['trial-note']['order'] = 'a1';
        $n['cta2']['type'] = 'link';
        $n['cta2']['props'] = ['content' => 'See pricing', 'href' => '#pricing'];
        $n['cta2']['style'] = ['base' => ['fontSize' => self::px(16), 'lineHeight' => 1.5,
            'color' => 'var(--cms-color-primary)', 'fontWeight' => 600, 'paddingY' => self::px(10), 'minHeight' => self::px(44)]];
        $n['hero-stage']['type'] = 'frame';
        $n['hero-stage']['layout'] = 'free';
        $n['hero-stage']['style'] = ['base' => ['background' => 'var(--cms-color-deep)',
            'radius' => self::px(24), 'overflow' => 'hidden', 'boxShadow' => '0 20px 48px rgba(17,61,54,0.14)']];
        $n['hero-stage']['constraints'] = ['base' => ['width' => 'fill', 'height' => self::px(300)],
            'md' => ['height' => self::px(360)]];
        $n['hero-visual']['constraints'] = ['base' => ['width' => self::pct(94), 'height' => self::pct(80),
            'left' => self::pct(3), 'top' => self::pct(3)]];
        $n['hero-caption']['constraints'] = ['base' => ['width' => self::pct(90), 'height' => 'hug',
            'left' => self::pct(5), 'bottom' => self::px(12)]];

        // Remove v2's mock interfaces, including the chart, without modifying that factory.
        $remove = ['f1-marker', 'f2-marker', 'f3-marker'];
        do {
            $before = count($remove);
            foreach ($n as $id => $node) {
                if (in_array($node['parent'], $remove, true) && ! in_array($id, $remove, true)) {
                    $remove[] = $id;
                }
            }
        } while (count($remove) !== $before);
        foreach ($remove as $id) {
            unset($n[$id]);
        }
        $assets = SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF)['assets'];
        foreach (['Under a minute', 'Categorised for you', 'Quarterly estimate'] as $i => $label) {
            $id = 'f'.($i + 1);
            $n[$id.'-marker'] = self::node($id.'-marker', 'frame', $id, 'a0', [], [
                'radius' => self::px(12), 'overflow' => 'hidden', 'background' => $i === 1 ? '#f4f0e8' : '#e7f2ee',
            ], 'free');
            $n[$id.'-marker']['constraints'] = ['base' => ['width' => 'fill', 'height' => self::px(224)]];
            $n[$id.'-window'] = self::node($id.'-window', 'frame', $id.'-marker', 'a0', [], ['overflow' => 'hidden'], 'free');
            $n[$id.'-window']['constraints'] = ['base' => ['width' => 'fill', 'height' => 'fill',
                'left' => self::px(0), 'top' => self::px(0)]];
            $asset = $assets[$i + 1];
            $n[$id.'-photo'] = self::node($id.'-photo', 'image', $id.'-window', 'a0', [
                'asset' => $asset['handle'], 'alt' => $asset['alt'], 'loading' => 'lazy', 'fit' => 'cover',
            ], [], null);
            $n[$id.'-photo']['constraints'] = ['base' => match ($i) {
                0 => ['width' => self::pct(150), 'height' => self::pct(150), 'left' => self::pct(-5), 'top' => self::pct(-25)],
                1 => ['width' => self::pct(160), 'height' => 'fill', 'left' => self::pct(-55), 'top' => self::px(0)],
                default => ['width' => self::pct(140), 'height' => self::pct(130), 'left' => self::pct(-40), 'top' => self::pct(-15)],
            }];
            $n[$id.'-chip'] = self::node($id.'-chip', 'text', $id.'-marker', 'a1', ['content' => $label], [
                'fontSize' => self::px(14), 'lineHeight' => 1.5, 'fontWeight' => 600, 'padding' => self::px(8),
                'radius' => self::px(6), 'background' => '#ffffff', 'color' => 'var(--cms-color-deep)', 'maxWidth' => self::px(224),
            ], null);
            $n[$id.'-chip']['constraints'] = ['base' => ['left' => self::px(12), 'bottom' => self::px(12), 'width' => 'hug', 'height' => 'hug']];
        }
        $n['features']['props']['anchor'] = 'features';

        // Balanced groups and a lighter slab keep the short quote connected to its mark.
        $n['proof-band']['style'] = ['base' => ['padding' => self::px(28), 'radius' => self::px(24),
            'background' => 'var(--cms-color-tint)', 'gap' => self::px(24)],
            'md' => ['padding' => self::px(32)], 'lg' => ['padding' => self::px(40)]];
        $n['proof-g']['style']['lg'] = ['columns' => 2, 'gap' => self::px(48), 'align' => 'center'];
        $n['proof-quote']['style']['base']['gap'] = self::px(12);
        foreach (['proof-used', 'proof-count', 'quote', 'quote-byline'] as $id) {
            $n[$id]['style']['base']['color'] = 'var(--cms-color-deep)';
        }
        $n['quote-icon']['style']['base']['fontSize'] = self::px(28);
        $n['quote-icon']['style']['base']['color'] = 'var(--cms-color-primary)';
        $n['quote']['style']['md']['fontSize'] = self::px(42);
        $n['proof-count']['style']['md']['fontSize'] = self::px(48);
        $n['quote-initial']['style']['base']['background'] = '#ffffff';

        // Real section links and a trial action, each with a 44px target.
        $n['footer-nav'] = self::node('footer-nav', 'stack', 'footer-c', 'a2', ['as' => 'nav'], [
            'direction' => 'column', 'gap' => self::px(8),
        ]);
        $n['footer-nav']['style']['md'] = ['direction' => 'row', 'wrap' => true, 'gap' => self::px(20)];
        foreach (['features' => ['Features', '#features'], 'pricing' => ['Pricing', '#pricing'],
            'trial' => ['Start a 30-day free trial', 'https://app.example.com/signup']] as $key => [$label, $href]) {
            $id = 'footer-'.$key;
            $n[$id] = self::node($id, 'link', 'footer-nav', 'a'.$key, ['content' => $label, 'href' => $href], [
                'fontSize' => self::px(14), 'lineHeight' => 1.5, 'color' => '#ffffff',
                'paddingY' => self::px(12), 'minHeight' => self::px(44),
            ], null);
        }
        unset($n['footer-link']);
        $n['footer-c']['style']['lg'] = ['direction' => 'column', 'gap' => self::px(20), 'align' => 'start'];

        foreach ($n as &$node) {
            foreach ($node['style'] as &$style) {
                if (($style['fontSize']['unit'] ?? null) === 'px' && $style['fontSize']['value'] < 14) {
                    $style['fontSize'] = self::px(14);
                }
            }
            unset($style);
            if ($node['type'] === 'shape') {
                $node['props']['decorative'] = true;
            }
        }
        unset($node);
        $doc['id'] .= '-v3';
        $doc['seq'] = count($n);

        return $doc;
    }

    public static function plain(): array
    {
        $doc = ReferencePages::plain(true);
        $doc['theme']['font']['body'] = ['family' => 'Inter', 'source' => 'bundled', 'weights' => [400, 600, 700], 'styles' => ['normal']];
        $n = &$doc['nodes'];

        // Run 573: under Charlotte 0.4's blocking checks the plain page was
        // defective, not merely plain. Its trial button and pricing link sat
        // touching in a block section (`link_spacing`), and nothing in it adapted
        // at md or lg (`responsive_layout`). Fixed with layout only, so it stays
        // plain: a gapped stack with the section spacing scale, and the two
        // plans side by side from md. No colour, type scale or decoration.
        $n['page']['layout'] = 'stack';
        $n['page']['style'] = ['base' => ['direction' => 'column', 'gap' => self::px(16)],
            'md' => ['paddingY' => self::px(32)], 'lg' => ['paddingY' => self::px(48)]];
        $n['plans'] = self::node('plans', 'grid', 'page', 'a07', [], ['columns' => 1, 'gap' => self::px(16)], 'grid');
        $n['plans']['style']['md'] = ['columns' => 2];
        foreach (['l7' => 'a0', 'l8' => 'a1'] as $id => $order) {
            $n[$id]['parent'] = 'plans';
            $n[$id]['order'] = $order;
        }
        unset($n);
        $doc['seq'] = count($doc['nodes']);
        $doc['id'] .= '-v3';

        return $doc;
    }

    public static function specimens(): array
    {
        return ReferencePages::specimens(images: true, premium: self::premium());
    }

    private static function node(string $id, string $type, string $parent, string $order, array $props, array $base, ?string $layout = 'stack'): array
    {
        $node = ['id' => $id, 'type' => $type, 'parent' => $parent, 'order' => $order, 'props' => $props, 'style' => ['base' => $base]];
        if ($layout !== null) {
            $node['layout'] = $layout;
        }

        return $node;
    }

    private static function px(int $value): array
    {
        return ['value' => $value, 'unit' => 'px'];
    }

    private static function pct(int $value): array
    {
        return ['value' => $value, 'unit' => '%'];
    }
}
