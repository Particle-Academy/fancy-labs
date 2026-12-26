<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Navigation\LabMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every lab page can reach the Overseer.
 *
 * ## Why this is a test and not a convention
 *
 * The Overseer is a flyout rather than a destination, because the moment you
 * want a sharper trial is the moment you are reading a verdict — so it has to
 * be on every lab, not on one of them.
 *
 * "Remember to mount it" is exactly the kind of rule that holds until someone
 * adds a lab. The new page would look completely right: correct header,
 * correct nav, correct content, and no trigger. Nothing would error, no test
 * would fail, and the only symptom is a person on that page having nowhere to
 * compose a trial from.
 *
 * That is this estate's most-shipped defect shape — a surface wired to nothing,
 * invisible because the absence looks like the absence of a feature rather than
 * a break.
 *
 * ## Why it reads the source rather than rendering
 *
 * PHPUnit cannot render React: the Inertia root is an empty `#app` div under
 * phpunit, so asserting on rendered output here would assert nothing and pass.
 * The honest check at this level is the source contract — does this page reach
 * the flyout, directly or through the shared chrome.
 */
final class LabPagesMountTheOverseerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The page components the labs render. Both labs are ONE page with a `lab`
     * prop; the nav check below follows each nav link to the component it
     * actually renders, so a lab given a page of its own fails there by name.
     */
    private const NAV_LAB_PAGES = [
        'Lab.tsx',
    ];

    /**
     * Lab pages that are not a nav destination of their own but still sit
     * inside a lab. A test's own page is where the gate and the lanes are, and
     * the run room is where a verdict is read -- the two moments a person is most
     * likely to want a sharper test.
     */
    private const INNER_LAB_PAGES = [
        'LabTest.tsx',
        'LabRun.tsx',
    ];

    public function test_every_lab_page_reaches_the_overseer_flyout(): void
    {
        foreach ([...self::NAV_LAB_PAGES, ...self::INNER_LAB_PAGES] as $page) {
            $path = resource_path('js/Pages/'.$page);

            $this->assertFileExists($path, "{$page} is listed as a lab page but does not exist.");

            $source = (string) file_get_contents($path);

            // Either it mounts the flyout itself, or it uses the shared chrome
            // that does. Both are correct; having neither is not.
            $mountsDirectly = str_contains($source, '<OverseerFlyout />');
            $usesChrome = str_contains($source, '<LabChrome');

            $this->assertTrue(
                $mountsDirectly || $usesChrome,
                "{$page} is a lab page with no way to reach the Overseer. Wrap it in <LabChrome> "
                .'or mount <OverseerFlyout /> directly.',
            );
        }
    }

    /** The shared chrome is one of the two ways above, so it must actually do it. */
    public function test_the_shared_chrome_mounts_the_flyout(): void
    {
        $source = (string) file_get_contents(resource_path('js/lab/LabChrome.tsx'));

        $this->assertStringContainsString(
            '<OverseerFlyout />',
            $source,
            'LabChrome no longer mounts the Overseer, so every page relying on it lost the trigger silently.',
        );
    }

    /**
     * The nav lists the labs; this list says which pages are labs. Each nav link
     * is FOLLOWED to the component it renders, rather than counted: two labs now
     * share one page, and a count would pass for a lab that grew a page of its
     * own nobody listed here.
     */
    public function test_every_lab_in_the_nav_renders_a_page_covered_above(): void
    {
        // The labs are the menu items whose route is a lab (App\Lab\Navigation\LabMenu).
        $labs = array_filter(LabMenu::ITEMS, static fn (array $item): bool => in_array($item['key'], ['flow', 'docs', 'sites'], true));

        $this->assertCount(3, $labs, 'Could not read the labs out of LabMenu.');

        foreach ($labs as ['key' => $key, 'href' => $href]) {
            $component = $this->get($href)->assertOk()->viewData('page')['component'];

            $this->assertContains(
                $component.'.tsx',
                self::NAV_LAB_PAGES,
                "The {$key} lab ({$href}) renders {$component}, which this test does not cover. Add it to NAV_LAB_PAGES, "
                .'or the Overseer check silently skips it.',
            );
        }
    }
}
