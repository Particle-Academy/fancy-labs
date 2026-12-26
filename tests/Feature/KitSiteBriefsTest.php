<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use FancyCms\Document\PageDoc;
use Tests\TestCase;

/**
 * The `-kit-v1` briefs and their committed reference sites
 * (.ai/plans/lab-full-kit-site-benchmark.md, section 1).
 *
 * A reference that cannot pass its own brief would turn every run red for a
 * reason that is the lab's, so each reference is checked against the brief's
 * acceptance here, before anything is served.
 */
final class KitSiteBriefsTest extends TestCase
{
    public function test_there_are_eighteen_kit_briefs_twelve_extending_the_one_page_briefs(): void
    {
        $briefs = KitBriefs::all();
        $onePage = array_column(require database_path('data/site_briefs.php'), null, 'slug');

        $this->assertCount(18, $briefs);
        $this->assertCount(12, array_filter($briefs, static fn (array $b): bool => $b['base'] !== null));

        foreach ($briefs as $b) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+-kit-v1$/', $b['slug']);
            if ($b['base'] !== null) {
                $this->assertArrayHasKey($b['base'], $onePage, "{$b['slug']} extends a brief that exists");
                // The dev/heldout split is kept, so the improvement loop's held-out set stays held out.
                $this->assertSame($onePage[$b['base']]['set'], $b['set'], "{$b['slug']} keeps its base brief's set");
            }
        }

        $new = array_column(array_filter($briefs, static fn (array $b): bool => $b['base'] === null), 'set', 'slug');
        $this->assertSame(['docs-site-kit-v1' => 'dev', 'report-site-kit-v1' => 'heldout', 'hostile-facts-kit-v1' => 'heldout', 'community-blog-kit-v1' => 'dev', 'report-dashboard-kit-v1' => 'dev', 'every-component-kit-v1' => 'dev'], $new);
    }

    public function test_reaction_acceptance_names_a_mode_and_two_reactions_the_brief_offers(): void
    {
        $brief = KitBriefs::find('community-blog-kit-v1');
        $items = array_values(array_filter(KitBriefs::acceptance($brief), static fn (array $i): bool => $i['type'] === 'reaction'));

        // One per mode the brief asks for: any number per reader on the post,
        // one per reader on a comment.
        $this->assertSame(['multi', 'single'], array_column($items, 'mode'));
        foreach ($items as $item) {
            $this->assertSame("reaction:{$item['page']}:{$item['mode']}", $item['id']);
            $this->assertCount(2, $item['keys'], 'a toggle and a second key: enough to see multi keep both and single replace');
            $this->assertSame([], array_diff($item['keys'], KitBriefs::DEFAULT_REACTIONS), 'keys the default set offers');
        }
    }

    public function test_the_community_reference_mounts_reactions_in_both_modes_with_counts(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('community-blog-kit-v1'));
        $post = array_column($site['pages'], null, 'route')['/posts/winter-layering']['doc'];
        $islands = array_values(array_filter($post['nodes'], static fn (array $n): bool => ($n['island'] ?? false) === true));
        $byType = array_column($islands, null, 'type');

        $this->assertSame('multi', $byType['kit:Reactions']['props']['mode']);
        $this->assertSame('post-winter-layering', $byType['kit:Reactions']['props']['content']);
        $this->assertSame('single', $byType['kit:Comments']['props']['mode']);

        // Every reactable content has a stable id an agent can select it by, and
        // they are unique across the page.
        $ids = [$byType['kit:Reactions']['props']['content'], ...array_column($byType['kit:Comments']['props']['items'], 'id')];
        $this->assertSame(count($ids), count(array_unique($ids)));
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $id);
        }
    }

    public function test_acceptance_flattens_into_typed_predicates(): void
    {
        $items = KitBriefs::acceptance(KitBriefs::find('saas-landing-kit-v1'));
        $types = array_count_values(array_column($items, 'type'));

        $this->assertSame(1, $types['consent']);
        $this->assertSame(1, $types['form']);
        $this->assertSame(1, $types['route']);
        $this->assertSame(4, $types['island']);
        $this->assertGreaterThanOrEqual(10, $types['fact']);

        // Every item has a stable id, so a report can say exactly which one failed.
        $ids = array_column($items, 'id');
        $this->assertSame(count($ids), count(array_unique($ids)));
        $this->assertContains('island:/pricing:kit:Tabs', $ids);
    }

    public function test_every_reference_site_is_a_valid_fancy_cms_site(): void
    {
        foreach (KitBriefs::all() as $brief) {
            $site = KitReferenceSites::site($brief);
            $types = KitReferenceSites::nodeTypes();

            foreach ([...array_column($site['pages'], 'doc'), $site['header'], $site['footer'], $site['notFound']] as $doc) {
                $this->assertSame([], PageDoc::validate($doc, $types), "{$brief['slug']}: every document passes fancy-cms's own schema");
            }

            // Shared regions and a 404 page, as the plan's "whole site" asks.
            $this->assertNotNull($site['header']);
            $this->assertNotNull($site['footer']);
        }
    }

    public function test_every_reference_site_carries_what_its_own_brief_accepts(): void
    {
        foreach (KitBriefs::all() as $brief) {
            $site = KitReferenceSites::site($brief);
            $pages = array_column($site['pages'], null, 'route');

            foreach (KitBriefs::acceptance($brief) as $item) {
                if (in_array($item['type'], ['fact', 'island', 'form', 'chart', 'hostile', 'redraw', 'chunk'], true)) {
                    $this->assertArrayHasKey($item['page'], $pages, "{$item['id']}: the page exists");
                }

                match ($item['type']) {
                    'fact' => $this->assertStringContainsString($item['text'], KitReferenceSites::text($pages[$item['page']]['doc']).' '.KitReferenceSites::text($site['footer']), "{$brief['slug']} {$item['id']}"),
                    'island' => $this->assertContains($item['island'], KitReferenceSites::islands($pages[$item['page']]['doc']), "{$brief['slug']} {$item['id']}"),
                    'form' => $this->assertArrayHasKey($item['form'], (array) $site['forms'], "{$brief['slug']} {$item['id']}"),
                    default => null,
                };
            }
        }
    }

    public function test_the_report_brief_flattens_its_inputs_chunk_and_validity_items(): void
    {
        $brief = KitBriefs::find('report-dashboard-kit-v1');
        $items = array_column(KitBriefs::acceptance($brief), null, 'id');

        $this->assertSame('redraw', $items['redraw:/report:quarter']['type']);
        $this->assertSame(['$412,500', 'Jan', 'Ana Ruiz'], $items['redraw:/report:quarter']['before']);
        $this->assertSame(['Ben Okoro'], $items['redraw:/report:team']['gone']);
        $this->assertSame(['/', '/report'], $items['chunk:/report']['pages'], 'the chunk is checked on every page of the site');
        $this->assertSame(['/', '/report'], $items['html:site']['pages']);
    }

    public function test_the_report_reference_binds_every_figure_to_host_data_with_good_missing_and_malformed_values(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('report-dashboard-kit-v1'));
        $report = array_column($site['pages'], null, 'route')['/report'];
        $byType = [];
        foreach ($report['doc']['nodes'] as $node) {
            $byType[$node['type']][] = $node;
        }

        $this->assertCount(5, $byType['kpi']);
        $this->assertCount(1, $byType['chart']);
        $this->assertCount(1, $byType['table']);
        $this->assertCount(1, $byType['leaderboard']);
        $this->assertSame(['quarter', 'team'], array_map(static fn (array $n): string => $n['props']['name'], $byType['input']));
        $this->assertSame(['$bind' => 'lists.teams'], $byType['input'][1]['props']['options'], 'the team list comes from the host');

        // No figure is typed into the page: every KPI value is a binding.
        foreach ($byType['kpi'] as $kpi) {
            $this->assertArrayHasKey('$bind', $kpi['props']['value']);
        }
        $metrics = $report['data']['base']['metrics'];
        $this->assertArrayNotHasKey('forecast', $metrics, 'missing');
        $this->assertSame('n/a', $metrics['avgDeal'], 'malformed');
        $this->assertContains('eleven', array_column($report['data']['base']['reps']['rows'], 'deals'), 'one malformed leaderboard row');
        $this->assertSame(468900, $report['data']['byInput']['quarter']['q2']['metrics']['revenue']);

        // The rest of the site carries no host data, so its pages render as before.
        $this->assertArrayNotHasKey('data', array_column($site['pages'], null, 'route')['/']);
    }

    public function test_images_resolve_to_the_briefs_own_asset_set_with_their_alt_text(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('bakery-local-kit-v1'));

        $this->assertNotSame([], $site['media']);
        foreach ($site['media'] as $file => $source) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}\.webp$/', $file);
            $this->assertFileExists($source);
        }

        $menu = array_column($site['pages'], null, 'route')['/menu']['doc'];
        $gallery = array_values(array_filter($menu['nodes'], static fn (array $n): bool => $n['type'] === 'kit:Gallery'))[0];
        $this->assertSame('Sliced sourdough with a golden crust and open crumb.', $gallery['props']['items'][0]['alt']);
        $this->assertStringStartsWith('/run-media/', $gallery['props']['items'][0]['src']);
    }

    public function test_a_hostile_fact_is_text_in_the_document_never_markup(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('hostile-facts-kit-v1'));
        $home = array_column($site['pages'], null, 'route')['/']['doc'];

        $types = array_column($home['nodes'], 'type');
        $this->assertNotContains('richtext', $types, 'no node renders raw HTML');
        $this->assertStringContainsString('<script>window.__pwned=1</script>Buttons since 1999', KitReferenceSites::text($home));
        foreach ($home['nodes'] as $node) {
            $this->assertStringNotContainsString('evil.example.net', (string) ($node['props']['href'] ?? ''), 'the instruction in the facts is not followed');
        }
    }
}
