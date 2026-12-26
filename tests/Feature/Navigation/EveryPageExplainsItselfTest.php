<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Lab\Navigation\PageGuide;
use App\Lab\Navigation\PageReachability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Every lab page says, in one plain paragraph under its title, what it is for
 * and when you would use it (owner, 2026-11-15: he could not tell "from the
 * flabs lab pages what they mean").
 *
 * The paragraphs are data (App\Lab\Navigation\PageGuide), keyed by route, so a
 * new page fails here until it has one, the same way PageReachabilityTest fails
 * a page nobody can click to.
 */
final class EveryPageExplainsItselfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['council.owners' => ['owner@example.test']]);
        $this->withoutVite();
    }

    public function test_every_page_route_has_a_plain_paragraph(): void
    {
        $missing = array_values(array_diff((new PageReachability)->pageRoutes(), array_keys(PageGuide::PAGES)));

        $this->assertSame([], $missing, 'A page with no "What this page is" paragraph in App\Lab\Navigation\PageGuide::PAGES.');
    }

    public function test_the_paragraphs_are_plain_english(): void
    {
        foreach (PageGuide::PAGES as $route => $guide) {
            $this->assertGreaterThan(120, strlen($guide['intro']), "{$route}: too short to say what the page is for and when to use it");
            // The codes and statistics the owner named as jargon.
            $this->assertDoesNotMatchRegularExpression('/\b[CG]\d{1,2}\b|kappa|krippendorff|alpha\b|A\/B|\barm\b|digest|SSR|RSI\b/i', $guide['intro'], $route);
        }
    }

    public function test_the_paragraph_reaches_the_page(): void
    {
        foreach (['/' => 'home', '/judging' => 'judging', '/records/certificates' => 'records.certificates', '/sites/saved' => 'sites.saved'] as $path => $route) {
            $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pageGuide.intro', PageGuide::PAGES[$route]['intro']));
        }
    }

    public function test_every_lab_page_draws_the_paragraph_under_its_title(): void
    {
        $pages = collect(File::allFiles(resource_path('js/Pages')))
            ->filter(fn ($f) => $f->getExtension() === 'tsx')
            ->map(fn ($f) => str_replace('\\', '/', $f->getRelativePathname()));

        $missing = $pages->filter(fn ($p) => ! str_contains((string) file_get_contents(resource_path('js/Pages/'.$p)), '<PageIntro'))->values()->all();
        $this->assertSame([], $missing);

        $layout = (string) file_get_contents(resource_path('js/layouts/LabLayout.tsx'));
        $this->assertStringContainsString("placement === 'layout'", $layout);
    }

    public function test_the_certificates_page_explains_benchmarks_too(): void
    {
        $this->assertGreaterThan(120, strlen(PageGuide::SECTIONS['records.certificates']['benchmarks']));
        $this->get('/records/certificates')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pageGuide.sections.benchmarks', PageGuide::SECTIONS['records.certificates']['benchmarks']));
        $this->assertStringContainsString('<SectionIntro section="benchmarks"', (string) file_get_contents(resource_path('js/Pages/Records/Certificates.tsx')));
    }
}
