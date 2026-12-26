<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\PageChecks;
use FancyCms\Document\PageJson;
use Tests\TestCase;

/**
 * The structural checks a built page must pass, computed from the document --
 * no model, no render. Each check is shown to FIRE on a page that breaks it and
 * to stay QUIET on one that does not, because a check that can only be green is
 * not a check.
 */
final class SitePageChecksTest extends TestCase
{
    /** A small page that passes every check. */
    private function good(): array
    {
        return [
            'id' => 'p', 'seq' => 4,
            'meta' => ['title' => 'Ledgerline: accounting for freelancers', 'slug' => '/', 'scrollMode' => 'smooth',
                'seo' => ['description' => 'Invoices, expenses and taxes in one place, without an accountant.']],
            'theme' => ['color' => ['ink' => '#0f172a', 'surface' => '#ffffff', 'primary' => '#0f766e']],
            'breakpoints' => ['base', 'md', 'lg'],
            'nodes' => [
                'hero' => ['id' => 'hero', 'type' => 'section', 'parent' => null, 'order' => 'a0', 'props' => [],
                    'style' => ['base' => ['background' => 'var(--cms-color-surface)', 'color' => 'var(--cms-color-ink)']]],
                'h1' => ['id' => 'h1', 'type' => 'heading', 'parent' => 'hero', 'order' => 'a0', 'props' => ['content' => 'Ledgerline', 'level' => 1], 'style' => ['base' => []]],
                'cta' => ['id' => 'cta', 'type' => 'button', 'parent' => 'hero', 'order' => 'a1',
                    'props' => ['label' => 'Start your free trial', 'href' => 'https://app.example.com/signup'],
                    'style' => ['base' => ['background' => 'var(--cms-color-primary)', 'color' => '#ffffff']]],
                'feat' => ['id' => 'feat', 'type' => 'section', 'parent' => null, 'order' => 'a1', 'props' => [], 'style' => ['base' => []]],
                'h2' => ['id' => 'h2', 'type' => 'heading', 'parent' => 'feat', 'order' => 'a0', 'props' => ['content' => 'Features'], 'style' => ['base' => []]],
                'img' => ['id' => 'img', 'type' => 'image', 'parent' => 'feat', 'order' => 'a1', 'props' => ['src' => '/a.jpg', 'alt' => 'A receipt being photographed'], 'style' => ['base' => []]],
            ],
        ];
    }

    private function codes(array $doc): array
    {
        return array_values(array_unique(array_column(PageChecks::check($doc), 'code')));
    }

    public function test_a_good_page_passes_every_check(): void
    {
        $this->assertSame([], PageChecks::check($this->good()));
    }

    public function test_no_h1_and_two_h1s_both_fire(): void
    {
        $none = $this->good();
        $none['nodes']['h1']['props']['level'] = 2;
        $this->assertContains('h1_count', $this->codes($none));

        $two = $this->good();
        $two['nodes']['h2']['props']['level'] = 1;
        $this->assertContains('h1_count', $this->codes($two));
    }

    public function test_a_heading_level_that_skips_fires_in_document_order(): void
    {
        $doc = $this->good();
        $doc['nodes']['h2']['props']['level'] = 3; // h1 then h3
        $this->assertContains('heading_skip', $this->codes($doc));
    }

    public function test_an_image_without_alt_fires(): void
    {
        $doc = $this->good();
        $doc['nodes']['img']['props']['alt'] = '  ';
        $this->assertContains('image_alt', $this->codes($doc));
    }

    public function test_a_placeholder_or_unsafe_link_fires(): void
    {
        foreach (['#', '', 'javascript:alert(1)'] as $href) {
            $doc = $this->good();
            $doc['nodes']['cta']['props']['href'] = $href;
            $this->assertContains('link_target', $this->codes($doc), "href '{$href}'");
        }
    }

    public function test_missing_or_overlong_meta_fires(): void
    {
        $doc = $this->good();
        unset($doc['meta']['seo']);
        $this->assertContains('meta_description', $this->codes($doc));

        $doc = $this->good();
        $doc['meta']['title'] = str_repeat('Long title ', 8);
        $this->assertContains('meta_title', $this->codes($doc));
    }

    public function test_placeholder_copy_fires(): void
    {
        foreach (['Lorem ipsum dolor sit amet', 'Feature 1', 'Your headline here', 'TODO: copy'] as $text) {
            $doc = $this->good();
            $doc['nodes']['h2']['props']['content'] = $text;
            $this->assertContains('placeholder_copy', $this->codes($doc), $text);
        }
    }

    public function test_low_contrast_text_fires_and_resolves_theme_tokens(): void
    {
        $doc = $this->good();
        // Light grey ink on the white surface: about 1.5:1.
        $doc['theme']['color']['ink'] = '#d1d5db';
        $found = array_values(array_filter(PageChecks::check($doc), fn ($d) => $d['code'] === 'contrast'));

        $this->assertNotSame([], $found);
        $this->assertSame('h1', $found[0]['node']);
        $this->assertLessThan(3.0, $found[0]['ratio']);
    }

    public function test_a_button_is_judged_on_its_own_background_not_the_sections(): void
    {
        // White label on the teal button clears 4.5:1 even though white on the
        // white section would not.
        $codes = $this->codes($this->good());
        $this->assertNotContains('contrast', $codes);
    }

    public function test_stored_explicit_small_heading_keeps_the_normal_text_contrast_threshold(): void
    {
        $doc = $this->good();
        $doc['nodes']['h2']['style']['base'] = ['fontSize' => ['value' => 16, 'unit' => 'px'], 'fontWeight' => 400, 'color' => '#777777'];
        $stored = PageJson::decodeDocument(PageJson::encodeDocument($doc));
        $found = array_values(array_filter(PageChecks::check($stored), fn ($d) => $d['code'] === 'contrast' && $d['node'] === 'h2'));
        $this->assertNotEmpty($found, 'A 16px heading needs 4.5:1 after the storage boundary too.');
    }

    public function test_an_unresolvable_colour_is_reported_as_unchecked_never_as_passing(): void
    {
        $doc = $this->good();
        $doc['nodes']['hero']['style']['base']['background'] = 'linear-gradient(90deg, #000, #fff)';
        $this->assertContains('contrast_unchecked', $this->codes($doc));
    }

    public function test_a_broken_document_is_reported_not_thrown(): void
    {
        $this->assertContains('document', $this->codes(['nodes' => 'nope']));
        $this->assertContains('document', $this->codes([]));
    }
}
