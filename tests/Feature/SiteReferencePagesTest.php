<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use Tests\TestCase;

/**
 * The controls must be what they claim before they can prove anything.
 *
 * The premium and plain pages pass every structural check (so a control that
 * fails reads as an instrument problem, never as the page). Each specimen that
 * names a structural check trips it -- and only the defect it was built with,
 * so a specimen cannot pass for the wrong reason.
 */
final class SiteReferencePagesTest extends TestCase
{
    public function test_the_premium_and_plain_pages_pass_every_structural_check(): void
    {
        $this->assertSame([], PageChecks::failures(PageChecks::check(ReferencePages::premium())), 'premium');
        $this->assertSame([], PageChecks::failures(PageChecks::check(ReferencePages::plain())), 'plain');
    }

    public function test_every_reference_page_is_a_valid_fancy_cms_document(): void
    {
        // The package's own validator, through a JSON round trip, which is how
        // a page reaches the browser. A control the real validator rejects would
        // fail for a reason that has nothing to do with what it controls.
        $docs = ['premium' => ReferencePages::premium(), 'plain' => ReferencePages::plain()];
        foreach (ReferencePages::specimens() as $name => $s) {
            $docs[$name] = $s['doc'];
        }

        foreach ($docs as $name => $doc) {
            // Through the package's codec: a PHP [] for an empty props/style map
            // must reach the wire as {}, which plain json_encode does not do.
            $wire = PageJson::decodeDocument(PageJson::encodeDocument($doc));
            $this->assertSame([], PageDoc::validate($wire), "{$name} is not a valid fancy-cms document");
        }
    }

    public function test_every_specimen_names_what_must_fire(): void
    {
        foreach (ReferencePages::specimens() as $name => $s) {
            $this->assertTrue($s['gate'] !== null || $s['low'] !== null || $s['check'] !== null, $name);
        }
    }

    public function test_each_structural_specimen_trips_its_check_and_no_other(): void
    {
        $premium = array_column(PageChecks::failures(PageChecks::check(ReferencePages::premium())), 'code');

        foreach (ReferencePages::specimens() as $name => $s) {
            if ($s['check'] === null) {
                continue;
            }
            $stored = PageJson::decodeDocument(PageJson::encodeDocument($s['doc']));
            $codes = array_values(array_unique(array_column(PageChecks::failures(PageChecks::check($stored)), 'code')));
            $this->assertContains($s['check'], $codes, $name);
            // `trips` is what certification scores a specimen against: every
            // code in it must fire, and nothing beyond it may.
            foreach ($s['trips'] as $trip) {
                $this->assertContains($trip, $codes, "{$name} does not trip {$trip}, which it records");
            }
            $this->assertSame($premium, array_values(array_diff($codes, $s['trips'])), "{$name} trips more than its own defect");
        }
    }

    public function test_the_premium_page_states_every_brief_fact(): void
    {
        $text = json_encode(ReferencePages::premium(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ([
            'Invoices, expenses and taxes in one place, without an accountant.',
            'Send an invoice in under a minute.',
            'Snap a receipt and it is categorised for you.',
            'A running estimate of the tax you will owe this quarter.',
            '1 user', 'Unlimited invoices', 'Up to 5 users', 'Team expenses', 'Priority support',
            '30-day free trial', 'No card required', '12,000 freelancers', 'I stopped dreading April.', 'Maya Okafor',
            'Start your free trial', 'https://app.example.com/signup', 'See pricing',
        ] as $fact) {
            $this->assertStringContainsString($fact, $text, "premium is missing: {$fact}");
        }
        $nodes = ReferencePages::premium()['nodes'];
        foreach (['solo' => '$9/month', 'studio' => '$24/month'] as $id => $price) {
            $this->assertSame($id.'-rate', $nodes[$id.'-price']['parent']);
            $this->assertSame($id.'-rate', $nodes[$id.'-period']['parent']);
            $this->assertSame($price, $nodes[$id.'-price']['props']['content'].$nodes[$id.'-period']['props']['content']);
        }
    }

    public function test_specimens_preserve_everything_outside_their_single_conceptual_defect(): void
    {
        foreach (ReferencePages::specimens() as $name => $specimen) {
            $expected = ReferencePages::premium();
            $actual = $specimen['doc'];
            if ($name === 'mobile-overflow') {
                unset($expected['nodes']['features-g']['constraints'], $actual['nodes']['features-g']['constraints']);
            } elseif ($name === 'low-contrast') {
                unset($expected['theme']['color']['muted'], $actual['theme']['color']['muted']);
            } elseif ($name === 'invented-fact') {
                unset($expected['nodes']['studio-price']['props']['content'], $actual['nodes']['studio-price']['props']['content']);
                unset($expected['nodes']['studio-list']['props']['items'], $actual['nodes']['studio-list']['props']['items']);
            } elseif ($name === 'broken-hierarchy') {
                foreach (['features-h', 'f1-h'] as $id) {
                    unset($expected['nodes'][$id]['props']['level'], $actual['nodes'][$id]['props']['level']);
                }
            } elseif ($name === 'missing-fact') {
                $removed = ['proof'];
                do {
                    $before = count($removed);
                    foreach ($expected['nodes'] as $id => $node) {
                        if (in_array($node['parent'], $removed, true) && ! in_array($id, $removed, true)) {
                            $removed[] = $id;
                        }
                    }
                } while (count($removed) !== $before);
                foreach ($removed as $id) {
                    $this->assertArrayNotHasKey($id, $actual['nodes']);
                    unset($expected['nodes'][$id]);
                }
            } else {
                $this->fail('A new specimen needs a single-defect contract.');
            }
            $this->assertSame($expected, $actual, $name);
        }
    }

    public function test_the_premium_hierarchy_uses_brief_copy_and_factual_supporting_content(): void
    {
        $nodes = ReferencePages::premium()['nodes'];
        $this->assertSame('Invoices, expenses and taxes in one place, without an accountant.', $nodes['title']['props']['content']);
        $this->assertSame('heading', $nodes['title']['type']);
        $this->assertSame(1, $nodes['title']['props']['level']);
        $this->assertSame('Start your free trial', $nodes['nav-trial']['props']['label']);
        $this->assertSame('https://app.example.com/signup', $nodes['nav-trial']['props']['href']);
        $this->assertSame('For teams', $nodes['studio-cue']['props']['content']);
        $this->assertSame('frame', $nodes['hero-visual']['type']);
        $this->assertTrue($nodes['hero-visual']['props']['decorative']);
        $this->assertTrue($nodes['hero-visual']['style']['base']['hidden']);
        $this->assertFalse($nodes['hero-visual']['style']['md']['hidden']);
        $this->assertArrayNotHasKey('overview-title', $nodes);
        $this->assertSame('proof-g', $nodes['proof-stat']['parent']);
        $this->assertSame('proof-g', $nodes['proof-quote']['parent']);
        $this->assertGreaterThanOrEqual(28, $nodes['quote']['style']['base']['fontSize']['value']);
        $this->assertSame('proof-quote', $nodes['quote-byline']['parent']);
        foreach (['trial-note', 'footer-t', 'footer-link'] as $id) {
            $this->assertGreaterThanOrEqual(16, $nodes[$id]['style']['base']['fontSize']['value'], $id);
        }
        $this->assertStringNotContainsString('Most popular', json_encode($nodes));
    }

    public function test_native_icons_add_decorative_art_without_product_ui_or_extra_claims(): void
    {
        $nodes = ReferencePages::premium()['nodes'];
        foreach (['f1-marker' => 'file-text', 'f2-marker' => 'receipt-text', 'f3-marker' => 'calculator', 'quote-icon' => 'quote'] as $id => $name) {
            $this->assertSame('icon', $nodes[$id]['type']);
            $this->assertSame(['name' => $name, 'decorative' => true], $nodes[$id]['props']);
        }
        $art = ['hero-visual'];
        foreach ($nodes as $id => $node) {
            if (in_array($node['parent'], $art, true)) {
                $art[] = $id;
            }
        }
        $this->assertGreaterThanOrEqual(7, count($art));
        $glyphs = [];
        foreach ($art as $id) {
            $node = $nodes[$id];
            $this->assertContains($node['type'], ['frame', 'shape', 'icon']);
            $this->assertArrayNotHasKey('island', $node);
            $this->assertArrayNotHasKey('className', $node);
            $this->assertEmpty($node['actions'] ?? []);
            if ($node['type'] === 'icon') {
                $this->assertTrue($node['props']['decorative']);
                $glyphs[] = $node['props']['name'];
            }
        }
        $this->assertEqualsCanonicalizing(['file-text', 'receipt-text', 'calculator'], $glyphs);
        $this->assertSame(56, $nodes['title']['style']['lg']['fontSize']['value']);
        $this->assertSame('I stopped dreading April.', $nodes['quote']['props']['content']);
    }

    public function test_an_in_page_link_needs_an_anchor_that_exists(): void
    {
        $doc = ReferencePages::premium();
        unset($doc['nodes']['pricing']['props']['anchor']);
        $this->assertContains('anchor_target', array_column(PageChecks::check($doc), 'code'));
    }
}
