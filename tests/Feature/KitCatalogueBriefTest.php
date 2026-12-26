<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitCatalogue;
use App\Lab\KitSite\KitCatalogueBrief;
use App\Lab\KitSite\KitReferenceSites;
use FancyCms\Document\PageDoc;
use Tests\TestCase;

/**
 * every-component-kit-v1: a site placing every kit island (owner, 2026-11-13), and
 * every chart kind of CC-fancy-0035.
 */
final class KitCatalogueBriefTest extends TestCase
{
    public function test_every_catalogue_island_is_placed_and_listed_for_checking(): void
    {
        $brief = KitBriefs::find(KitCatalogueBrief::SLUG);
        $site = KitReferenceSites::site($brief);
        $placed = [];
        foreach ($site['pages'] as $page) {
            foreach ($page['doc']['nodes'] as $node) {
                $placed[] = $node['type'];
            }
        }
        $types = KitCatalogue::types();
        $this->assertGreaterThanOrEqual(180, count($types));
        $this->assertSame([], array_values(array_diff($types, $placed)), 'every kit island is on a page');

        $checked = array_merge(...array_values($brief['acceptance']['catalogue']));
        $this->assertSame([], array_values(array_diff($types, $checked)), 'every kit island is checked in the browser');
        $this->assertContains('echart', $checked);
    }

    public function test_charts_has_every_react_fancy_chart_kind_and_echart_nodes(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find(KitCatalogueBrief::SLUG));
        $charts = array_column($site['pages'], null, 'route')['/charts'];
        $kinds = [];
        $echarts = 0;
        foreach ($charts['doc']['nodes'] as $node) {
            if ($node['type'] === 'react-fancy:Chart') {
                $kinds[] = $node['props']['kind'];
            }
            $echarts += $node['type'] === 'echart' ? 1 : 0;
        }
        $this->assertEqualsCanonicalizing(KitCatalogueBrief::CHART_KINDS, array_values(array_unique($kinds)));
        $this->assertSame(3, $echarts);
        $this->assertSame([12, 15, 14, 18], $charts['data']['base']['invoices']['counts']);
    }

    public function test_every_reference_page_is_a_valid_document_and_container_islands_hold_a_child(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find(KitCatalogueBrief::SLUG));
        foreach ($site['pages'] as $page) {
            $this->assertSame([], PageDoc::validate($page['doc'], KitReferenceSites::nodeTypes()), $page['route']);
            foreach ($page['doc']['nodes'] as $id => $node) {
                if (str_contains($node['type'], ':') && KitCatalogue::holdsChildren($node['type'])) {
                    $children = array_filter($page['doc']['nodes'], static fn (array $n): bool => $n['parent'] === $id);
                    $this->assertNotEmpty($children, "{$node['type']} on {$page['route']} holds a child node");
                }
            }
        }
        $this->assertContains('react-fancy:Tabs', $site['islands']);
    }

    public function test_acceptance_has_a_catalogue_item_per_page_at_three_widths(): void
    {
        $items = array_values(array_filter(KitBriefs::acceptance(KitBriefs::find(KitCatalogueBrief::SLUG)), static fn (array $i): bool => $i['type'] === 'catalogue'));
        $this->assertCount(count(KitCatalogueBrief::PAGES), $items);
        foreach ($items as $item) {
            $this->assertSame([375, 768, 1280], $item['widths']);
            $this->assertSame("catalogue:{$item['page']}", $item['id']);
        }
    }

    public function test_the_lab_copy_of_the_catalogue_is_fancy_cms_uis_when_the_sibling_is_checked_out(): void
    {
        $ui = dirname(base_path()).'/fancy-cms-ui/src/kit';
        if (! is_dir($ui)) {
            $this->markTestSkipped('fancy-cms-ui is not checked out beside the lab.');
        }
        foreach (['catalogue.json', 'families.json'] as $file) {
            $this->assertSame(file_get_contents($ui.'/'.$file), file_get_contents(resource_path('kit-site/kit-catalogue/'.$file)), $file);
        }
    }
}
