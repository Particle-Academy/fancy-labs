<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Lab\Navigation\LabMenu;
use App\Lab\Navigation\PageReachability;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\TestCase;

/**
 * Every page the lab serves can be reached by clicking from the home page
 * (owner, 2026-11-13: "stop building pages without updating the menu").
 *
 * /owner/passkeys shipped with a route, a page and a browser test, and no way
 * to get there from the menu. Nothing failed, because an orphan breaks nothing:
 * it is only a page nobody finds. So reachability is a checked claim now --
 * a page route is in LabMenu, or PageReachability names the reachable page that
 * links to it AND the link text that page's source must contain, or it is
 * exempted with a reason.
 */
final class PageReachabilityTest extends TestCase
{
    public function test_the_scan_finds_the_pages_it_should(): void
    {
        $pages = (new PageReachability)->pageRoutes();

        // The instrument, checked: a scan that found nothing would pass below.
        $this->assertGreaterThanOrEqual(23, count($pages), 'found only '.count($pages).' page routes');
        foreach (['home', 'owner.passkeys', 'judging.score', 'tests.show'] as $name) {
            $this->assertContains($name, $pages, "the scan missed {$name}");
        }
        // Not pages: JSON, files, redirects.
        foreach (['records.kit-host.build-log', 'judging.score.state', 'sites.capture'] as $name) {
            $this->assertNotContains($name, $pages, "{$name} is not an Inertia page");
        }
    }

    public function test_no_page_route_is_an_orphan(): void
    {
        $this->assertSame([], (new PageReachability)->orphans(),
            'These pages cannot be reached by clicking from the home page. Put them in App\Lab\Navigation\LabMenu, '
            .'or name the page that links to them in PageReachability::LINKED_FROM.');
    }

    public function test_every_claimed_link_is_in_the_source_it_names(): void
    {
        $this->assertSame([], (new PageReachability)->brokenLinks(), 'A LINKED_FROM entry names a link its source file does not contain.');
    }

    public function test_no_entry_names_a_route_that_is_not_a_page(): void
    {
        $this->assertSame([], (new PageReachability)->staleEntries());
    }

    public function test_every_exemption_gives_a_reason(): void
    {
        // One assertion over the whole set: a loop asserted nothing while EXEMPT
        // was empty, which PHPUnit rightly reports as a risky test.
        $shrugs = array_filter(PageReachability::EXEMPT, fn (string $reason): bool => strlen($reason) <= 40);

        $this->assertSame([], $shrugs, 'Each exemption needs a reason, not a shrug.');
    }

    public function test_a_page_nobody_links_to_is_reported(): void
    {
        Route::get('/orphan-for-test', fn () => Inertia::render('Lab'))->name('orphan.for-test');
        Route::getRoutes()->refreshNameLookups();

        $this->assertContains('orphan.for-test', (new PageReachability)->pageRoutes());
        $this->assertSame(['orphan.for-test'], (new PageReachability)->orphans());
    }

    public function test_a_page_linked_only_from_an_unreachable_page_is_reported(): void
    {
        Route::get('/orphan-parent', fn () => Inertia::render('Lab'))->name('orphan.parent');
        Route::get('/orphan-child', fn () => Inertia::render('Lab'))->name('orphan.child');
        Route::getRoutes()->refreshNameLookups();

        $reach = new PageReachability(['orphan.child' => ['from' => 'orphan.parent', 'file' => 'resources/js/layouts/LabLayout.tsx', 'link' => 'labMenu']]);

        $this->assertSame(['orphan.child', 'orphan.parent'], $reach->orphans());
    }

    public function test_a_menu_entry_reaches_its_page(): void
    {
        $this->assertContains('owner.passkeys', array_keys((new PageReachability)->reachable()));
        $this->assertSame('/owner/passkeys', collect(LabMenu::ITEMS)->firstWhere('key', 'owner-passkeys')['href']);
    }
}
