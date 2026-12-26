<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Lab\Navigation\LabMenu;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * One menu, the same on every page (owner, 2026-11-13: "please unify the flabs
 * menu. it's different on every page.").
 *
 * The menu is defined ONCE, server side, in App\Lab\Navigation\LabMenu, and
 * handed to every page as the shared `labMenu` prop; the one layout
 * (resources/js/layouts/LabLayout.tsx) draws exactly that. So "the same on every
 * page" is asserted here on the real responses, not on a source file.
 */
final class LabMenuTest extends TestCase
{
    use RefreshDatabase;

    /** The top-level order the owner asked for. */
    private const ORDER = ['flow', 'docs', 'sites', 'records', 'judging', 'spend', 'owner-passkeys'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['council.owners' => ['owner@example.test']]);
        $this->withoutVite();
    }

    /** @return array<string, mixed> */
    private function menuOn(string $path): array
    {
        $menu = null;
        $this->get($path)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$menu): void {
            $menu = $page->toArray()['props']['labMenu'] ?? null;
        });
        $this->assertIsArray($menu, "{$path} has no labMenu prop, so its menu is not the shared one");

        return $menu;
    }

    public function test_every_top_level_page_carries_the_identical_menu_apart_from_the_active_item(): void
    {
        $paths = array_map(static fn (array $item): string => $item['href'], LabMenu::ITEMS);
        $this->assertGreaterThanOrEqual(7, count($paths));

        $shapes = [];
        foreach ($paths as $path) {
            $items = $this->menuOn($path)['items'];
            $this->assertSame(self::ORDER, array_column($items, 'key'), "the menu on {$path} is not in the agreed order");
            $active = array_values(array_filter($items, static fn (array $i): bool => $i['active']));
            $this->assertCount(1, $active, "{$path}: exactly one item is the current section");
            $this->assertSame($path, $active[0]['href'], "{$path} highlights {$active[0]['href']}");
            $shapes[$path] = array_map(static fn (array $i): array => [$i['key'], $i['label'], $i['href']], $items);
        }

        $this->assertCount(1, array_unique(array_map('serialize', $shapes)), 'the menu differs between pages');
    }

    public function test_owner_items_are_withheld_when_no_owner_is_configured(): void
    {
        config(['council.owners' => []]);

        $keys = array_column($this->menuOn('/')['items'], 'key');
        $this->assertNotContains('council', $keys);
        $this->assertNotContains('owner-passkeys', $keys);
        $this->assertSame(['flow', 'docs', 'sites', 'records', 'judging', 'spend'], $keys);
    }

    public function test_owner_passkeys_is_in_the_menu_and_current_on_its_page(): void
    {
        $menu = $this->menuOn('/owner/passkeys');
        $item = collect($menu['items'])->firstWhere('key', 'owner-passkeys');

        $this->assertSame(['key' => 'owner-passkeys', 'label' => 'Owner passkeys', 'href' => '/owner/passkeys', 'active' => true], $item);
    }

    public function test_sub_sections_sit_under_their_section_with_the_current_one_marked(): void
    {
        $this->assertSame(
            [['runs', false], ['findings', true], ['saved', false]],
            array_map(static fn (array $s): array => [$s['key'], $s['active']], $this->menuOn('/sites/findings')['sections']),
        );
        $this->assertSame(
            ['index', 'certificates', 'kit-host', 'deletions', 'storage'],
            array_column($this->menuOn('/records/kit-host')['sections'], 'key'),
        );
        $this->assertSame('judging', collect($this->menuOn('/judging/catalog')['items'])->firstWhere('active', true)['key']);
        // A section with no sub-pages draws no second row.
        $this->assertSame([], $this->menuOn('/')['sections']);
    }

    public function test_a_test_page_marks_the_lab_its_test_is_in(): void
    {
        $test = (new LabTests)->draft(new TestSpec('documents', 'A docs test', 'brief', 'structural', 'semantic', kind: 'workbook'), 'overseer');

        $menu = $this->menuOn('/tests/'.$test['id']);
        $this->assertSame('docs', collect($menu['items'])->firstWhere('active', true)['key']);
    }

    public function test_every_menu_href_is_a_route_that_answers(): void
    {
        foreach (LabMenu::ITEMS as $item) {
            $this->get($item['href'])->assertOk();
            foreach (LabMenu::SECTIONS[$item['key']] ?? [] as $section) {
                $this->get($section['href'])->assertOk();
            }
        }
    }
}
