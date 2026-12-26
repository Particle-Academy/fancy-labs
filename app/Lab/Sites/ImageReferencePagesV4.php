<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/**
 * Version 4: the Ledgerline page redesigned after run 1995's content review.
 *
 * Additive. premium-v3 stays as it is, because its stored judgments set
 * Charlotte's target ({@see ReferenceTarget}).
 *
 * Every word is a fact from the brief. The supplied photos show blank objects, so
 * each one carries the step it stands for ("Snap a receipt", then "Categorised
 * for you"). Nothing here imitates the product's interface or shows made-up data.
 */
final class ImageReferencePagesV4
{
    public const REFERENCES = ['premium-v4'];

    private const TRIAL = 'https://app.example.com/signup';

    private const SHADOW = '0 18px 40px rgba(17,61,54,0.18)';

    public static function document(string $reference): array
    {
        if (! in_array($reference, self::REFERENCES, true)) {
            throw new SiteRefused('reference_missing');
        }

        return self::premium();
    }

    public static function premium(): array
    {
        $doc = ImageReferencePagesV3::premium();
        $doc['nodes'] = self::without($doc['nodes'], ['hero-stage', 'features', 'pricing', 'proof', 'footer']);
        $n = &$doc['nodes'];
        $photos = [];
        foreach (SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF)['assets'] as $asset) {
            $photos[$asset['handle']] = $asset;
        }

        self::header($n);
        self::hero($n, $photos);
        self::features($n, $photos);
        self::pricing($n);
        self::proof($n);
        self::closing($n);
        self::footer($n);
        unset($n);

        $doc['id'] = preg_replace('/-v3$/', '-v4', $doc['id']);
        $doc['seq'] = count($doc['nodes']);

        return $doc;
    }

    private static function header(array &$n): void
    {
        $n['header']['style']['base']['border'] = '0 solid transparent';
        $n['header']['style']['base']['paddingY'] = self::px(16);
    }

    /** Copy beside a tall photo; two step cards overlap its edges. */
    private static function hero(array &$n, array $photos): void
    {
        $n['hero']['style']['base']['paddingY'] = self::px(32);
        $n['hero']['style']['md']['paddingY'] = self::px(48);
        $n['hero']['style']['lg'] = ['paddingY' => self::px(56)];
        $n['hero-g']['style']['base']['gap'] = self::px(40);
        $n['hero-g']['style']['lg'] = ['columns' => 2, 'gap' => self::px(64), 'align' => 'center'];
        $n['title']['style']['base']['fontSize'] = self::px(38);
        $n['title']['style']['md']['fontSize'] = self::px(56);
        $n['title']['style']['lg']['fontSize'] = self::px(50);
        $n['ctas']['style']['base']['gap'] = self::px(20);

        $n['hero-stage'] = self::node('hero-stage', 'frame', 'hero-g', 'a1', [], [], 'free');
        $n['hero-stage']['constraints'] = ['base' => ['width' => 'fill', 'height' => self::px(372)],
            'md' => ['height' => self::px(500)], 'lg' => ['height' => self::px(520)]];
        // The frame rounds the photo: an image node does not clip itself.
        $n['hero-window'] = self::node('hero-window', 'frame', 'hero-stage', 'a0', [], ['radius' => self::px(24), 'overflow' => 'hidden'], 'free');
        $n['hero-window']['constraints'] = [
            'base' => ['width' => 'fill', 'height' => self::px(300), 'left' => self::px(0), 'top' => self::px(0)],
            'md' => ['height' => self::px(440)], 'lg' => ['height' => self::px(460)],
        ];
        self::photo($n, 'hero-visual', 'hero-window', 'a0', $photos['hero'], [], 'eager');
        $n['hero-visual']['constraints'] = ['base' => ['width' => 'fill', 'height' => 'fill', 'left' => self::px(0), 'top' => self::px(0)]];
        self::card($n, 'hero-step', 'hero-stage', 'a1', [
            'direction' => 'column', 'gap' => self::px(14), 'padding' => self::px(18), 'radius' => self::px(18),
            'background' => '#ffffff', 'boxShadow' => self::SHADOW,
        ]);
        $n['hero-step']['constraints'] = ['base' => ['left' => self::px(16), 'right' => self::px(16), 'bottom' => self::px(0)],
            'md' => ['left' => self::px(32), 'right' => self::px(32)]];
        self::row($n, 'hero-steps', 'hero-step', 'a0', ['justify' => 'between', 'gap' => self::px(8)]);
        foreach ([['file-text', 'Invoices'], ['receipt-text', 'Expenses'], ['calculator', 'Taxes']] as $i => [$icon, $label]) {
            self::row($n, 'hero-step'.$i, 'hero-steps', 'a'.$i, ['gap' => self::px(10)]);
            $n['hero-step'.$i]['style']['base']['direction'] = 'column';
            $n['hero-step'.$i]['style']['md'] = ['direction' => 'row'];
            self::badge($n, 'hero-step'.$i.'-icon', 'hero-step'.$i, 'a0', $icon, 'var(--cms-color-tint)', 'var(--cms-color-primary)');
            self::text($n, 'hero-step'.$i.'-text', 'hero-step'.$i, 'a1', $label, 16, 600, 'var(--cms-color-ink)');
        }
    }

    /** One wide panel and two half panels, so the row has a lead story. */
    private static function features(array &$n, array $photos): void
    {
        self::section($n, 'features', 'a2', 'var(--cms-color-paper)');
        $n['features']['props']['anchor'] = 'features';
        self::heading($n, 'features-h', 'features-c', 'a0', 'Less admin. More clarity.', 2, 36, 48);
        $n['features-c']['style']['base']['gap'] = self::px(40);

        $n['features-g'] = self::node('features-g', 'stack', 'features-c', 'a1', [], ['gap' => self::px(24)]);
        self::panel($n, 'f1', 'features-g', 'a0', 'var(--cms-color-deep)', true);
        $n['f1']['style']['lg'] = ['columns' => 2];
        $n['features-pair'] = self::node('features-pair', 'grid', 'features-g', 'a1', [], ['columns' => 1, 'gap' => self::px(24)], 'grid');
        $n['features-pair']['style']['md'] = ['columns' => 2];
        self::panel($n, 'f2', 'features-pair', 'a0', '#f4f0e8');
        self::panel($n, 'f3', 'features-pair', 'a1', 'var(--cms-color-tint)');

        self::feature($n, 'f1', $photos['invoice'], 'Invoicing', 'Send an invoice in under a minute.',
            [['file-text', 'Invoice'], ['send', 'Sent in under a minute']], true);
        self::feature($n, 'f2', $photos['receipt'], 'Expenses', 'Snap a receipt and it is categorised for you.',
            [['camera', 'Snap a receipt'], ['tag', 'Categorised']]);
        self::feature($n, 'f3', $photos['tax'], 'Tax estimates', 'A running estimate of the tax you will owe this quarter.',
            [['calendar', 'This quarter'], ['calculator', 'Tax estimate']]);
    }

    private static function panel(array &$n, string $id, string $parent, string $order, string $background, bool $wide = false): void
    {
        $n[$id] = self::node($id, 'grid', $parent, $order, [], ['columns' => 1, 'gap' => self::px(0),
            'radius' => self::px(24), 'overflow' => 'hidden', 'background' => $background], 'grid');
        $n[$id.'-copy'] = self::node($id.'-copy', 'stack', $id, 'a0', [], ['gap' => self::px(12), 'padding' => self::px(28),
            'justify' => $wide ? 'center' : 'start']);
        $n[$id.'-copy']['style']['md'] = ['padding' => self::px(36)];
        if ($wide) {
            $n[$id.'-copy']['style']['lg'] = ['padding' => self::px(56)];
        }
    }

    private static function feature(array &$n, string $id, array $photo, string $title, string $body, array $steps, bool $wide = false): void
    {
        self::heading($n, $id.'-h', $id.'-copy', 'a0', $title, 3, $wide ? 32 : 26, $wide ? 40 : 28);
        self::text($n, $id.'-p', $id.'-copy', 'a1', $body, 18, 400, $wide ? '#d3ebe3' : 'var(--cms-color-muted)');
        if ($wide) {
            $n[$id.'-h']['style']['base']['color'] = '#ffffff';
            $n[$id.'-p']['style']['md'] = ['fontSize' => self::px(20)];
        }
        $n[$id.'-stage'] = self::node($id.'-stage', 'frame', $id, 'a1', [], ['overflow' => 'hidden'], 'free');
        $n[$id.'-stage']['constraints'] = ['base' => ['width' => 'fill', 'height' => self::px($wide ? 300 : 280)],
            'md' => ['height' => self::px($wide ? 400 : 320)]];
        self::photo($n, $id.'-photo', $id.'-stage', 'a0', $photo, []);
        $n[$id.'-photo']['constraints'] = ['base' => ['width' => 'fill', 'height' => 'fill', 'left' => self::px(0), 'top' => self::px(0)]];

        // The step the photo stands for, start to result.
        self::card($n, $id.'-flow', $id.'-stage', 'a1', ['direction' => 'column', 'gap' => self::px(10)]);
        $n[$id.'-flow']['constraints'] = ['base' => ['left' => self::px(20), 'bottom' => self::px(20)],
            'md' => ['left' => self::px($wide ? 36 : 24), 'bottom' => self::px($wide ? 36 : 24)]];
        foreach ($steps as $i => [$icon, $label]) {
            $last = $i === array_key_last($steps);
            $step = $id.'-step'.$i;
            self::row($n, $step, $id.'-flow', 'a'.$i, ['gap' => self::px(10), 'paddingY' => self::px(10), 'paddingX' => self::px(14),
                'radius' => self::px(12), 'background' => $last ? 'var(--cms-color-primary)' : '#ffffff', 'boxShadow' => self::SHADOW]);
            $color = $last ? '#ffffff' : 'var(--cms-color-deep)';
            self::icon($n, $step.'-icon', $step, 'a0', $icon, 20, $color);
            self::text($n, $step.'-text', $step, 'a1', $label, 16, 600, $color);
        }
    }

    /** The promise on the left, both plans on the right. */
    private static function pricing(array &$n): void
    {
        self::section($n, 'pricing', 'a3', 'var(--cms-color-surface)');
        $n['pricing']['props']['anchor'] = 'pricing';
        $n['pricing-g'] = self::node('pricing-g', 'stack', 'pricing-c', 'a0', [], ['direction' => 'column', 'gap' => self::px(40)]);
        $n['pricing-intro'] = self::node('pricing-intro', 'stack', 'pricing-g', 'a0', [], ['gap' => self::px(16)]);
        self::heading($n, 'pricing-h', 'pricing-intro', 'a0', 'A plan for your kind of work.', 2, 36, 48);
        self::text($n, 'pricing-note', 'pricing-intro', 'a1', 'Both plans include a 30-day free trial. No card required to start.', 18, 400, 'var(--cms-color-muted)');
        $n['plans'] = self::node('plans', 'grid', 'pricing-g', 'a1', [], ['columns' => 1, 'gap' => self::px(24)], 'grid');
        $n['plans']['style']['md'] = ['columns' => 2];
        foreach ([
            ['solo', 'Solo', '$9', ['1 user', 'Unlimited invoices'], false],
            ['studio', 'Studio', '$24', ['Up to 5 users', 'Team expenses', 'Priority support'], true],
        ] as $i => [$id, $name, $price, $items, $dark]) {
            $ink = $dark ? '#ffffff' : 'var(--cms-color-ink)';
            $soft = $dark ? '#d3ebe3' : 'var(--cms-color-muted)';
            self::card($n, $id, 'plans', 'a'.$i, ['justify' => 'between', 'gap' => self::px(32), 'padding' => self::px(28), 'radius' => self::px(24),
                'background' => $dark ? 'var(--cms-color-deep)' : '#ffffff',
                'border' => '1px solid '.($dark ? 'var(--cms-color-deep)' : 'var(--cms-color-line)')]);
            $n[$id]['style']['md'] = ['padding' => self::px(36)];
            $n[$id.'-content'] = self::node($id.'-content', 'stack', $id, 'a0', [], ['gap' => self::px(20)]);
            self::heading($n, $id.'-h', $id.'-content', 'a0', $name, 3, 24, 24);
            $n[$id.'-h']['style']['base']['color'] = $ink;
            self::row($n, $id.'-rate', $id.'-content', 'a1', ['align' => 'end', 'gap' => self::px(4)]);
            self::text($n, $id.'-price', $id.'-rate', 'a0', $price, 56, 700, $ink);
            $n[$id.'-price']['style']['base']['lineHeight'] = 1;
            self::text($n, $id.'-period', $id.'-rate', 'a1', '/month', 18, 400, $soft);
            $n[$id.'-list'] = self::node($id.'-list', 'stack', $id.'-content', 'a2', [], ['gap' => self::px(12)]);
            foreach ($items as $j => $item) {
                self::row($n, $id.'-item'.$j, $id.'-list', 'a'.$j, ['gap' => self::px(12)]);
                self::icon($n, $id.'-item'.$j.'-icon', $id.'-item'.$j, 'a0', 'check', 20, $dark ? '#8fd3c1' : 'var(--cms-color-primary)');
                self::text($n, $id.'-item'.$j.'-text', $id.'-item'.$j, 'a1', $item, 17, 400, $ink);
            }
            self::button($n, $id.'-cta', $id, 'a1', 'Start your free trial with '.$name,
                $dark ? '#ffffff' : 'var(--cms-color-primary)', $dark ? 'var(--cms-color-deep)' : '#ffffff');
            // One line beside its neighbour at 768 px.
            $n[$id.'-cta']['style']['base']['paddingX'] = self::px(8);
            $n[$id.'-cta']['style']['base']['fontSize'] = self::px(16);
            $n[$id.'-cta']['style']['md'] = ['fontSize' => self::px(15)];
            $n[$id.'-cta']['style']['lg'] = ['fontSize' => self::px(17)];
        }
    }

    private static function proof(array &$n): void
    {
        self::section($n, 'proof', 'a4', 'var(--cms-color-paper)');
        $n['proof-g'] = self::node('proof-g', 'stack', 'proof-c', 'a0', [], ['gap' => self::px(32), 'align' => 'center']);
        self::heading($n, 'proof-h', 'proof-g', 'a0', 'Used by 12,000 freelancers', 2, 24, 28);
        $n['proof-h']['style']['base']['color'] = 'var(--cms-color-primary)';
        $n['proof-h']['style']['base']['textAlign'] = 'center';
        self::text($n, 'quote', 'proof-g', 'a1', '“I stopped dreading April.”', 48, 400, 'var(--cms-color-deep)');
        $n['quote']['style']['base'] = [...$n['quote']['style']['base'], 'fontFamily' => 'var(--cms-font-quote)', 'lineHeight' => 1.1, 'textAlign' => 'center'];
        $n['quote']['style']['md'] = ['fontSize' => self::px(72)];
        $n['quote']['style']['lg'] = ['fontSize' => self::px(88)];
        self::text($n, 'quote-byline', 'proof-g', 'a2', 'Maya Okafor, illustrator', 18, 600, 'var(--cms-color-ink)');
    }

    private static function closing(array &$n): void
    {
        self::section($n, 'closing', 'a5', 'var(--cms-color-primary)', 56, 72);
        $n['closing-g'] = self::node('closing-g', 'stack', 'closing-c', 'a0', [], ['direction' => 'column', 'gap' => self::px(28)]);
        $n['closing-g']['style']['md'] = ['align' => 'start'];
        $n['closing-g']['style']['lg'] = ['direction' => 'row', 'justify' => 'between', 'align' => 'center'];
        $n['closing-copy'] = self::node('closing-copy', 'stack', 'closing-g', 'a0', [], ['gap' => self::px(12)]);
        self::heading($n, 'closing-h', 'closing-copy', 'a0', 'Invoices, expenses and taxes in one place.', 2, 32, 40);
        $n['closing-h']['style']['base']['color'] = '#ffffff';
        self::text($n, 'closing-note', 'closing-copy', 'a1', '30-day free trial. No card required to start.', 18, 400, '#ffffff');
        self::button($n, 'closing-cta', 'closing-g', 'a1', 'Start your free trial', '#ffffff', 'var(--cms-color-deep)');
        $n['closing-cta']['constraints'] = ['base' => ['width' => 'fill'], 'md' => ['width' => 'hug']];
    }

    private static function footer(array &$n): void
    {
        self::section($n, 'footer', 'a6', 'var(--cms-color-deep)', 48, 56, 'footer');
        $n['footer-g'] = self::node('footer-g', 'stack', 'footer-c', 'a0', [], ['direction' => 'column', 'gap' => self::px(32)]);
        $n['footer-g']['style']['md'] = ['direction' => 'row', 'justify' => 'between', 'align' => 'start'];
        $n['footer-brand'] = self::node('footer-brand', 'stack', 'footer-g', 'a0', [], ['gap' => self::px(8)]);
        self::text($n, 'footer-name', 'footer-brand', 'a0', 'Ledgerline', 24, 700, '#ffffff');
        self::text($n, 'footer-t', 'footer-brand', 'a1', 'Accounting software for freelancers.', 16, 400, '#d3ebe3');
        $n['footer-nav'] = self::node('footer-nav', 'stack', 'footer-g', 'a1', ['as' => 'nav'], ['direction' => 'column', 'gap' => self::px(4)]);
        $n['footer-nav']['style']['md'] = ['direction' => 'row', 'gap' => self::px(32)];
        foreach ([['features', 'Features', '#features'], ['pricing', 'Pricing', '#pricing'], ['trial', 'Start your free trial', self::TRIAL]] as $i => [$key, $label, $href]) {
            $n['footer-'.$key] = self::node('footer-'.$key, 'link', 'footer-nav', 'a'.$i, ['content' => $label, 'href' => $href], [
                'fontSize' => self::px(16), 'lineHeight' => 1.5, 'fontWeight' => 600, 'color' => '#ffffff', 'paddingY' => self::px(10), 'minHeight' => self::px(44),
            ], null);
        }
    }

    private static function section(array &$n, string $id, string $order, string $background, int $base = 72, int $md = 104, ?string $as = null): void
    {
        $n[$id] = self::node($id, 'section', '', $order, $as === null ? [] : ['as' => $as], [
            'background' => $background, 'paddingX' => self::px(20), 'paddingY' => self::px($base)], null);
        $n[$id]['parent'] = null;
        $n[$id]['style']['md'] = ['paddingX' => self::px(32), 'paddingY' => self::px($md)];
        $n[$id.'-c'] = self::node($id.'-c', 'stack', $id, 'a0', [], ['maxWidth' => self::px(1120), 'marginX' => 'auto', 'direction' => 'column']);
    }

    private static function heading(array &$n, string $id, string $parent, string $order, string $content, int $level, int $base, int $md): void
    {
        $n[$id] = self::node($id, 'heading', $parent, $order, ['content' => $content, 'level' => $level], ['fontSize' => self::px($base), 'lineHeight' => 1.15,
            'fontWeight' => 700, 'letterSpacing' => ['value' => -0.02, 'unit' => 'rem'], 'color' => 'var(--cms-color-ink)'], null);
        $n[$id]['style']['md'] = ['fontSize' => self::px($md)];
    }

    private static function text(array &$n, string $id, string $parent, string $order, string $content, int $size, int $weight, string $color): void
    {
        $n[$id] = self::node($id, 'text', $parent, $order, ['content' => $content], ['fontSize' => self::px($size), 'lineHeight' => 1.5,
            'fontWeight' => $weight, 'color' => $color], null);
    }

    private static function icon(array &$n, string $id, string $parent, string $order, string $name, int $size, string $color): void
    {
        $n[$id] = self::node($id, 'icon', $parent, $order, ['name' => $name, 'decorative' => true], ['fontSize' => self::px($size), 'lineHeight' => 1, 'color' => $color], null);
    }

    private static function badge(array &$n, string $id, string $parent, string $order, string $name, string $background, string $color): void
    {
        self::icon($n, $id, $parent, $order, $name, 22, $color);
        $n[$id]['style']['base'] += ['padding' => self::px(10), 'radius' => self::px(12), 'background' => $background];
        $n[$id]['constraints'] = ['base' => ['width' => self::px(42), 'height' => self::px(42)]];
    }

    private static function photo(array &$n, string $id, string $parent, string $order, array $asset, array $style, string $loading = 'lazy'): void
    {
        $n[$id] = self::node($id, 'image', $parent, $order, ['asset' => $asset['handle'], 'alt' => $asset['alt'], 'loading' => $loading, 'fit' => 'cover'], $style, null);
    }

    private static function button(array &$n, string $id, string $parent, string $order, string $label, string $background, string $color): void
    {
        $n[$id] = self::node($id, 'button', $parent, $order, ['label' => $label, 'href' => self::TRIAL, 'variant' => 'primary'], [
            'fontSize' => self::px(17), 'lineHeight' => 1.4, 'fontWeight' => 600, 'paddingY' => self::px(16), 'paddingX' => self::px(24), 'minHeight' => self::px(48),
            'radius' => self::px(10), 'textAlign' => 'center', 'background' => $background, 'color' => $color], null);
    }

    private static function card(array &$n, string $id, string $parent, string $order, array $style): void
    {
        $n[$id] = self::node($id, 'card', $parent, $order, [], $style);
    }

    private static function row(array &$n, string $id, string $parent, string $order, array $style): void
    {
        $n[$id] = self::node($id, 'stack', $parent, $order, [], $style + ['direction' => 'row', 'align' => 'center']);
    }

    private static function without(array $nodes, array $remove): array
    {
        do {
            $before = count($remove);
            foreach ($nodes as $id => $node) {
                if (in_array($node['parent'], $remove, true) && ! in_array($id, $remove, true)) {
                    $remove[] = $id;
                }
            }
        } while (count($remove) !== $before);

        return array_diff_key($nodes, array_flip($remove));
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
