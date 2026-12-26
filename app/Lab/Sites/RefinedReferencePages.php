<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** Additive v2 controls: original image references and their saved runs stay v1. */
final class RefinedReferencePages
{
    public const REFERENCES = ['premium-v2', 'plain-v2', 'mobile-overflow-v2', 'low-contrast-v2',
        'invented-fact-v2', 'missing-fact-v2', 'broken-hierarchy-v2', 'missing-alt-v2'];

    public static function document(string $reference): array
    {
        if (! in_array($reference, self::REFERENCES, true)) {
            throw new SiteRefused('reference_missing');
        }

        return match ($reference) {
            'premium-v2' => self::premium(),
            'plain-v2' => self::plain(),
            default => self::specimens()[substr($reference, 0, -3)]['doc'],
        };
    }

    public static function premium(): array
    {
        $doc = ReferencePages::premium(true);
        $n = &$doc['nodes'];

        // A compact wordmark/navigation row keeps the primary hero CTA prominent.
        $n['header']['style']['base']['paddingY'] = self::px(18);
        $n['header-c']['style']['base'] = ['direction' => 'row', 'align' => 'center', 'justify' => 'between',
            'gap' => self::px(16), 'maxWidth' => self::px(1120), 'marginX' => 'auto'];
        $n['header-nav']['style']['base']['justify'] = 'end';
        $n['nav-trial']['style']['base']['hidden'] = true;
        $n['nav-trial']['style']['md']['hidden'] = false;
        $n['nav-trial']['style']['lg'] = ['hidden' => false];

        // Tight copy/CTA rhythm, a larger headline and a framed approved image.
        $n['hero']['style']['base']['paddingY'] = self::px(48);
        $n['hero']['style']['md']['paddingY'] = self::px(72);
        $n['hero']['style']['lg'] = ['paddingY' => self::px(56)];
        $n['hero-g']['style']['base']['gap'] = self::px(40);
        $n['hero-g']['style']['lg']['gap'] = self::px(56);
        $n['hero-copy']['style']['base']['gap'] = self::px(20);
        $n['title']['style']['base']['fontSize'] = self::px(40);
        $n['title']['style']['base']['lineHeight'] = 1.06;
        $n['title']['style']['base']['letterSpacing'] = ['value' => -0.04, 'unit' => 'rem'];
        $n['title']['style']['md']['fontSize'] = self::px(60);
        $n['title']['style']['lg']['fontSize'] = self::px(64);
        $n['ctas']['style']['base']['marginY'] = self::px(0);
        $n['ctas']['style']['base']['wrap'] = true;
        $n['ctas']['style']['md']['marginY'] = self::px(0);
        $n['trial-note']['style']['base']['fontSize'] = self::px(14);
        $n['hero-stage'] = self::node('hero-stage', 'card', 'hero-g', 'a1', [], [
            'background' => 'var(--cms-color-deep)', 'padding' => self::px(14), 'radius' => self::px(24),
            'gap' => self::px(20), 'boxShadow' => '0 24px 56px rgba(17,61,54,0.16)',
        ]);
        $n['hero-visual']['parent'] = 'hero-stage';
        $n['hero-visual']['order'] = 'a0';
        $n['hero-visual']['style']['base']['radius'] = self::px(12);
        $n['hero-caption'] = self::node('hero-caption', 'text', 'hero-stage', 'a1',
            ['content' => 'Invoices. Expenses. Tax estimates.'], [
                'fontSize' => self::px(14), 'fontWeight' => 600, 'lineHeight' => 1.5,
                'color' => '#ffffff', 'paddingX' => self::px(8), 'paddingY' => self::px(4),
            ], null);

        // Tablet rows give each illustration and its explanation a full column.
        $n['features']['style']['base']['paddingY'] = self::px(64);
        $n['features']['style']['md']['paddingY'] = self::px(96);
        $n['features']['style']['lg'] = ['paddingY' => self::px(80)];
        $n['features-c']['style']['base']['gap'] = self::px(40);
        $n['features-h']['style']['base']['fontSize'] = self::px(36);
        $n['features-h']['style']['md']['fontSize'] = self::px(48);
        $n['features-g']['style']['md'] = ['columns' => 1, 'gap' => self::px(24)];
        $n['features-g']['style']['lg'] = ['columns' => 3, 'gap' => self::px(24), 'align' => 'start'];
        foreach (['f1', 'f2', 'f3'] as $id) {
            $n[$id]['layout'] = 'grid';
            $n[$id]['style'] = [
                'base' => ['columns' => 1, 'padding' => self::px(20), 'gap' => self::px(24),
                    'radius' => self::px(18), 'border' => '1px solid var(--cms-color-line)', 'background' => '#ffffff'],
                'md' => ['columns' => 2, 'padding' => self::px(24), 'align' => 'center'],
                'lg' => ['columns' => 1, 'align' => 'stretch'],
            ];
            $n[$id.'-copy'] = self::node($id.'-copy', 'stack', $id, 'a1', [], ['gap' => self::px(12)]);
            $n[$id.'-copy']['style']['lg'] = ['minHeight' => self::px(112)];
            $n[$id.'-h']['parent'] = $id.'-copy';
            $n[$id.'-p']['parent'] = $id.'-copy';
            $n[$id.'-h']['style']['base']['fontSize'] = self::px(24);
            $n[$id.'-h']['style']['md']['fontSize'] = self::px(24);
            $n[$id.'-p']['style']['base']['fontSize'] = self::px(16);
            $n[$id.'-marker'] = self::node($id.'-marker', 'card', $id, 'a0', [], [
                'padding' => self::px(20), 'gap' => self::px(16), 'minHeight' => self::px(200),
                'radius' => self::px(12), 'background' => $id === 'f3' ? 'var(--cms-color-deep)' : 'var(--cms-color-tint)',
            ]);
            $n[$id.'-marker']['constraints'] = ['base' => ['width' => 'fill', 'height' => self::px(224)]];
        }
        self::invoice($n);
        self::expense($n);
        self::tax($n);

        // Prices remain exact; richer grouping gives both plans equal emphasis.
        $n['pricing']['style']['base']['paddingY'] = self::px(72);
        $n['pricing']['style']['md']['paddingY'] = self::px(96);
        $n['pricing-c']['style']['base']['gap'] = self::px(32);
        $n['pricing-h']['style']['base']['fontSize'] = self::px(36);
        $n['pricing-h']['style']['md']['fontSize'] = self::px(48);
        $n['plans']['style']['base']['gap'] = self::px(24);
        foreach (['solo', 'studio'] as $id) {
            $n[$id]['style']['base']['radius'] = self::px(18);
            $n[$id]['style']['base']['padding'] = self::px(28);
            $n[$id.'-cue']['props']['content'] = $id === 'solo' ? '1 user' : 'Up to 5 users';
            $n[$id.'-cta']['props']['variant'] = 'primary';
            $n[$id.'-cta']['style']['base']['background'] = 'var(--cms-color-primary)';
            $n[$id.'-cta']['style']['base']['color'] = '#ffffff';
        }

        // A deliberate testimonial moment, with an initial mark rather than a fake portrait.
        $n['proof']['style']['base']['paddingY'] = self::px(72);
        $n['proof']['style']['md']['paddingY'] = self::px(96);
        $n['proof-h']['style']['base']['fontSize'] = self::px(36);
        $n['proof-h']['style']['md']['fontSize'] = self::px(48);
        $n['proof-band']['style'] = [
            'base' => ['padding' => self::px(28), 'radius' => self::px(24), 'background' => 'var(--cms-color-deep)', 'gap' => self::px(32)],
            'md' => ['padding' => self::px(48)],
            'lg' => ['padding' => self::px(64)],
        ];
        $n['proof-g']['style'] = ['base' => ['columns' => 1, 'gap' => self::px(40), 'align' => 'center'],
            'md' => ['columns' => 1], 'lg' => ['columns' => 2, 'gap' => self::px(64)]];
        $n['proof-used']['style']['base']['letterSpacing'] = ['value' => 0.1, 'unit' => 'rem'];
        $n['proof-count']['style']['base']['fontSize'] = self::px(40);
        $n['proof-count']['style']['base']['lineHeight'] = 1.1;
        $n['proof-count']['style']['md']['fontSize'] = self::px(56);
        $n['proof-stat']['style']['base']['gap'] = self::px(20);
        $n['proof-quote']['style']['base']['gap'] = self::px(24);
        $n['quote-icon']['style']['base']['fontSize'] = self::px(40);
        $n['quote']['style']['base'] = ['fontSize' => self::px(36), 'fontFamily' => 'Georgia, serif',
            'lineHeight' => 1.15, 'fontWeight' => 400, 'color' => '#ffffff'];
        $n['quote']['style']['md']['fontSize'] = self::px(48);
        $n['quote-person'] = self::node('quote-person', 'stack', 'proof-quote', 'a2', [],
            ['direction' => 'row', 'gap' => self::px(16), 'align' => 'center']);
        $n['quote-initial'] = self::node('quote-initial', 'text', 'quote-person', 'a0', ['content' => 'MO'], [
            'padding' => self::px(14), 'radius' => self::px(40), 'fontSize' => self::px(16),
            'fontWeight' => 700, 'color' => 'var(--cms-color-deep)', 'background' => 'var(--cms-color-tint)',
        ], null);
        $n['quote-byline']['parent'] = 'quote-person';
        $n['quote-byline']['style']['base']['fontSize'] = self::px(16);
        $n['footer-link']['props'] = ['content' => 'Start your free trial', 'href' => 'https://app.example.com/signup'];
        $n['footer-c']['style']['base']['gap'] = self::px(24);
        $doc['id'] .= '-refined-v2';
        $doc['seq'] = count($n);

        return $doc;
    }

    public static function plain(): array
    {
        $doc = ReferencePages::plain(true);
        foreach ($doc['nodes'] as $id => $node) {
            if ($node['type'] === 'image' && $node['props']['asset'] !== 'hero') {
                unset($doc['nodes'][$id]);
            }
        }
        $doc['id'] .= '-refined-v2';
        $doc['seq'] = count($doc['nodes']);

        return $doc;
    }

    public static function specimens(): array
    {
        return ReferencePages::specimens(images: true, premium: self::premium());
    }

    private static function invoice(array &$n): void
    {
        $n['invoice-sheet'] = self::node('invoice-sheet', 'card', 'f1-marker', 'a0', [], [
            'padding' => self::px(16), 'gap' => self::px(14), 'background' => '#ffffff',
            'radius' => self::px(8), 'border' => '1px solid var(--cms-color-line)',
        ]);
        self::panelTitle($n, 'invoice-label', 'invoice-sheet', 'Invoice', 'file-text');
        self::bar($n, 'invoice-line1', 'invoice-sheet', 'a1', 76, 5, '#c3d7d1');
        self::bar($n, 'invoice-line2', 'invoice-sheet', 'a2', 52, 5, '#c3d7d1');
        self::bar($n, 'invoice-rule', 'invoice-sheet', 'a3', 100, 1, '#dce6e2');
        $n['invoice-status'] = self::node('invoice-status', 'text', 'invoice-sheet', 'a4', ['content' => 'Under a minute'], [
            'fontSize' => self::px(12), 'lineHeight' => 1.5, 'fontWeight' => 600, 'padding' => self::px(6),
            'radius' => self::px(6), 'background' => 'var(--cms-color-tint)', 'color' => 'var(--cms-color-deep)',
        ], null);
    }

    private static function expense(array &$n): void
    {
        $n['f2-marker']['style']['base']['background'] = '#f4f0e8';
        $n['receipt-sheet'] = self::node('receipt-sheet', 'card', 'f2-marker', 'a0', [], [
            'padding' => self::px(16), 'gap' => self::px(14), 'background' => '#ffffff',
            'radius' => self::px(8), 'border' => '1px dashed #c8c4ba',
        ]);
        self::panelTitle($n, 'receipt-label', 'receipt-sheet', 'Receipt', 'receipt-text');
        foreach ([84, 62, 76] as $i => $width) {
            self::bar($n, 'receipt-line'.$i, 'receipt-sheet', 'a'.($i + 1), $width, 4, '#d1d0c9');
        }
        $n['receipt-category'] = self::node('receipt-category', 'text', 'receipt-sheet', 'a4', ['content' => 'Categorised for you'], [
            'fontSize' => self::px(12), 'lineHeight' => 1.5, 'fontWeight' => 600, 'padding' => self::px(6),
            'radius' => self::px(6), 'background' => 'var(--cms-color-tint)', 'color' => 'var(--cms-color-deep)',
        ], null);
    }

    private static function tax(array &$n): void
    {
        self::panelTitle($n, 'tax-label', 'f3-marker', 'Quarterly tax estimate', 'calculator', true);
        $n['tax-chart'] = self::node('tax-chart', 'stack', 'f3-marker', 'a1', [], [
            'direction' => 'row', 'align' => 'end', 'gap' => self::px(12), 'minHeight' => self::px(104),
        ]);
        foreach ([42, 72, 96, 80] as $i => $height) {
            self::bar($n, 'tax-bar'.$i, 'tax-chart', 'a'.$i, 20, $height, $i === 2 ? '#ffffff' : '#80b5a8');
        }
    }

    private static function panelTitle(array &$n, string $id, string $parent, string $text, string $icon, bool $dark = false): void
    {
        $n[$id] = self::node($id, 'stack', $parent, 'a0', [], ['direction' => 'row', 'align' => 'center', 'gap' => self::px(10)]);
        $color = $dark ? '#ffffff' : 'var(--cms-color-deep)';
        $n[$id.'-icon'] = self::node($id.'-icon', 'icon', $id, 'a0', ['name' => $icon, 'decorative' => true],
            ['fontSize' => self::px(20), 'lineHeight' => 1, 'color' => $color], null);
        $n[$id.'-text'] = self::node($id.'-text', 'text', $id, 'a1', ['content' => $text],
            ['fontSize' => self::px(14), 'lineHeight' => 1.5, 'fontWeight' => 600, 'color' => $color], null);
    }

    private static function bar(array &$n, string $id, string $parent, string $order, int $width, int $height, string $color): void
    {
        $n[$id] = self::node($id, 'shape', $parent, $order, [], ['background' => $color, 'radius' => self::px(3)], null);
        $n[$id]['constraints'] = ['base' => ['width' => ['value' => $width, 'unit' => '%'], 'height' => self::px($height)]];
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
}
