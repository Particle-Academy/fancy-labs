<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every page renders through the ONE lab layout, and no page draws a menu of
 * its own (owner, 2026-11-13: "please unify the flabs menu. it's different on
 * every page.").
 *
 * The layout is not something a page opts into: app.tsx assigns it to every
 * page it resolves, overwriting whatever the page set, so a new page gets the
 * menu without anyone remembering. What a page could still do is draw a second
 * menu inside its body, and that is what the scan below refuses.
 *
 * PHP cannot render the TSX, so this reads the source; the browser check
 * (tests/browser/lab-menu.mjs) compares the rendered menus.
 */
final class EveryPageUsesTheSharedLayoutTest extends TestCase
{
    public function test_both_entries_assign_the_lab_layout_to_every_resolved_page(): void
    {
        foreach (['app.tsx', 'ssr.tsx'] as $entry) {
            $source = (string) file_get_contents(resource_path('js/'.$entry));

            $this->assertStringContainsString("import { labLayout, type LaidOutPage } from './layouts/LabLayout';", $source, $entry);
            // Assigned, not defaulted: `??=` would let a page keep a layout of its own.
            // And the render function, not the component: fancy-inertia CALLS
            // `Page.layout(child)`, so a component there runs outside Inertia.
            $this->assertMatchesRegularExpression('/\.default\.layout = labLayout;/', $source, $entry);
            $this->assertDoesNotMatchRegularExpression('/\.layout \?\?=/', $source, $entry);
        }
    }

    public function test_the_layout_draws_the_shared_menu_prop_with_react_fancy(): void
    {
        $layout = (string) file_get_contents(resource_path('js/layouts/LabLayout.tsx'));

        $this->assertStringContainsString("from '@particle-academy/react-fancy'", $layout);
        $this->assertStringContainsString('<Navbar', $layout);
        $this->assertStringContainsString('labMenu', $layout);
    }

    public function test_no_page_draws_a_menu_of_its_own(): void
    {
        $pages = collect(File::allFiles(resource_path('js/Pages')))->filter(fn ($f) => $f->getExtension() === 'tsx');
        $this->assertGreaterThan(20, $pages->count());

        $offenders = [];
        foreach ($pages as $file) {
            $source = (string) file_get_contents($file->getPathname());
            foreach (['<Navbar', '<nav', '<Sidebar', 'LabNav', 'SitesSections', 'RecordsSections', '.layout =', 'council-nav-'] as $needle) {
                if (str_contains($source, $needle)) {
                    $offenders[] = $file->getRelativePathname().': '.$needle;
                }
            }
        }

        $this->assertSame([], $offenders, 'A page draws its own navigation. The menu is App\Lab\Navigation\LabMenu, drawn by LabLayout.');
    }

    public function test_the_old_per_page_menus_are_gone(): void
    {
        foreach (['LabNav.tsx', 'SitesSections.tsx', 'RecordsSections.tsx', 'council-nav.ts'] as $file) {
            $this->assertFileDoesNotExist(resource_path('js/lab/'.$file), "{$file} is a second menu");
        }
    }
}
