<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancySeoChecks;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\LaravelHost\StepBook;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `fancy-seo-host-v1`: particle-academy/fancy-seo in a REAL Laravel host (the
 * starter kit, the candidate, and the half a consumer writes, the overlay
 * lanes/laravel-host/fancy-seo/host), fetched over HTTP as a crawler fetches it.
 *
 * The runs under tests/Fixtures/laravel-host/fancy-seo are REAL captures
 * (LaravelHostRunner::capture):
 *
 * - `candidate` is the candidate as it stands (main, 2527998). It fails exactly
 *   `markdown`: the package registers its `{path}.md` catch-all in its own
 *   boot(), BEFORE the host's routes/web.php, so a host route ending in `.md`
 *   is shadowed and answers 404. That is a real defect, found by this test.
 * - `good` is the candidate with ONE fix (`seo-fix-markdown-last`: the
 *   catch-all registered in a booted() callback, after every other route). It
 *   passes every step.
 * - each broken host is that fixed tree with ONE more patch (named in the
 *   fixture's `sabotage`) and fails exactly its step.
 *
 * A check that passes every host proves nothing. Every step also has a mutant
 * that fails exactly it.
 */
final class LaravelHostFancySeoTest extends TestCase
{
    private const LANE = 'fancy-seo';

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = FancySeoChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(FancySeoChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(FancySeoChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_candidate_as_it_stands_fails_exactly_markdown_because_its_catch_all_shadows_the_hosts_md_routes(): void
    {
        $run = $this->real('candidate');
        $this->assertSame('none', $run['sabotage']);
        $out = FancySeoChecks::evaluate($run);

        $this->assertSame(['markdown'], $this->failed($out));
        $this->assertStringContainsString('host .md route', $this->step($out, 'markdown')['problems'][0]);
        $this->assertSame(404, $run['live']['markdown']['host_route']['status']);
    }

    public function test_the_good_run_is_a_real_capture_of_every_scenario_and_the_client_leg(): void
    {
        $run = $this->real('good');
        $this->assertSame('seo-fix-markdown-last', $run['sabotage']);
        $this->assertSame('fancy-seo', $run['repo']);
        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(LaravelHostScenarios::inProcess('fancy-seo'), array_keys($run['inproc']['scenarios']));
        $this->assertSame('0.6.0', $run['inproc']['versions']['fancy-seo']['changelog']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['base']);
        $this->assertNull($run['aux']);
        $this->assertSame(200, $run['live']['markdown']['host_route']['status']);
        // The served /robots.txt is the starter kit's static file: recorded, never gated.
        $this->assertSame(['static-robots-shadow'], array_column($run['live']['findings'], 'id'));
        $this->assertFalse($run['live']['findings'][0]['gated']);
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // FancySeo::sitemapUrls() discarding a returned list in silence, as through v0.5.0.
            'a provider that returns its URLs empties the sitemap in silence' => ['seo-v050-sitemap-silent', ['sitemap-contract']],
            // SeoController::sitemap() without the robots leak guard, as through v0.2.1.
            'the sitemap advertises robots-disallowed paths' => ['seo-v020-no-leak-guard', ['sitemap']],
            // head.blade.php's json_encode without JSON_HEX_TAG.
            'a JSON-LD value breaks out of its script' => ['seo-no-hex-tag', ['json-ld']],
            // FancySeo::absoluteImage() leaving a root-relative image relative.
            'the social card image is relative' => ['seo-relative-image', ['head']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_step(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertSame($fixture, $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(FancySeoChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the run recorded, and must fail exactly the
     * steps named. They pin the checks themselves, not the host.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        $body = static function (array &$r, string $where, string $key, string $from, string $to): void {
            $r['live'][$where][$key]['body'] = str_replace($from, $to, $r['live'][$where][$key]['body'], $n);
            if ($n === 0) {
                throw new \LogicException("mutant: \"{$from}\" is not in {$where}.{$key}");
            }
        };

        return [
            'the canonical is relative' => [['head'], static function (array &$r) use ($body): void {
                $body($r, 'pages', 'guide', 'rel="canonical" href="'.$r['base'], 'rel="canonical" href="');
            }],
            'the route resolver beat the controller' => [['head'], static function (array &$r) use ($body): void {
                $body($r, 'pages', 'layered', '<title inertia>Controller title wins</title>', '<title inertia>Route title layer</title>');
            }],
            'a hostile title went out raw' => [['head'], static function (array &$r): void {
                $r['live']['pages']['hostile']['body'] .= '<script>alert(1)</script>';
            }],
            'a JSON-LD script lost its nonce' => [['json-ld'], static function (array &$r) use ($body): void {
                $body($r, 'pages', 'guide', ' nonce="lab-nonce-7f3a91"', '');
            }],
            'the route\'s JSON-LD node changed type' => [['json-ld'], static function (array &$r) use ($body): void {
                $body($r, 'pages', 'layered', '"@type":"BreadcrumbList"', '"@type":"Breadcrumbs"');
            }],
            'the admin page is indexable' => [['noindex'], static function (array &$r) use ($body): void {
                $body($r, 'pages', 'admin', 'content="noindex, nofollow"', 'content="index, follow"');
            }],
            'the draft is in the sitemap' => [['sitemap'], static function (array &$r) use ($body): void {
                $body($r, 'files', 'sitemap', '</urlset>', '  <url><loc>'.$r['base'].'/lab-seo/guides/lab-seo-draft-never-public</loc><changefreq>weekly</changefreq><priority>0.8</priority></url>'."\n".'</urlset>');
            }],
            'the sitemap is served as HTML' => [['sitemap'], static function (array &$r): void {
                $r['live']['files']['sitemap']['type'] = 'text/html; charset=UTF-8';
            }],
            'a returned list did not throw' => [['sitemap-contract'], static function (array &$r): void {
                $r['inproc']['scenarios']['contract-returns-list']['threw'] = null;
            }],
            'the idiomatic chain threw' => [['sitemap-contract'], static function (array &$r): void {
                $r['inproc']['scenarios']['contract-returns-builder']['threw'] = 'LogicException: Sitemap provider #1 returned 1 URL(s)';
            }],
            'the broken provider answered a 200' => [['sitemap-contract'], static function (array &$r): void {
                $r['inproc']['scenarios']['contract-served']['status'] = 200;
            }],
            'an AI crawler has no group' => [['robots'], static function (array &$r): void {
                $r['inproc']['scenarios']['robots-kernel']['body'] = str_replace('User-agent: ClaudeBot', 'User-agent: SomeOtherBot', $r['inproc']['scenarios']['robots-kernel']['body']);
            }],
            'the Sitemap line is relative' => [['robots'], static function (array &$r): void {
                $o = &$r['inproc']['scenarios']['robots-kernel'];
                $o['body'] = str_replace('Sitemap: '.$o['base'], 'Sitemap: ', $o['body']);
            }],
            'llms.txt lists the draft' => [['llms'], static function (array &$r): void {
                $r['live']['files']['llms']['body'] .= "- [Draft](/lab-seo/guides/lab-seo-draft-never-public): draft\n";
            }],
            'robots points at a missing llms.txt' => [['llms'], static function (array &$r): void {
                $r['inproc']['scenarios']['llms-unregistered']['robots']['body'] .= "# LLM index: http://localhost/llms.txt\n";
            }],
            'security.txt has expired' => [['well-known'], static function (array &$r): void {
                $r['live']['files']['security']['body'] = preg_replace('/^Expires: .*$/m', 'Expires: 2020-01-01T00:00:00+00:00', $r['live']['files']['security']['body']);
                $r['live']['files']['security_root']['body'] = $r['live']['files']['security']['body'];
            }],
            'security.txt without a contact answered' => [['well-known'], static function (array &$r): void {
                $r['inproc']['scenarios']['security-no-contact']['well_known'] = 200;
            }],
            'the host\'s .md route was shadowed' => [['markdown'], static function (array &$r): void {
                $r['live']['markdown']['host_route']['status'] = 404;
            }],
            'an unknown .md answered' => [['markdown'], static function (array &$r): void {
                $r['live']['markdown']['unknown']['status'] = 200;
            }],
            'the relative canonical was not flagged' => [['validate'], static function (array &$r): void {
                $o = &$r['inproc']['scenarios']['validate-json'];
                $o['findings'] = array_values(array_filter($o['findings'], static fn (array $f): bool => $f['route'] !== 'lab.validate.relative'));
            }],
            'the linter exited 0 on errors' => [['validate'], static function (array &$r): void {
                $r['inproc']['scenarios']['validate-json']['exit'] = 0;
            }],
            'a noindex route was linted' => [['validate'], static function (array &$r): void {
                $r['inproc']['scenarios']['validate-json']['findings'][] = ['route' => 'lab.admin.validate-hidden', 'uri' => '/x', 'severity' => 'error', 'message' => 'Missing <title>'];
            }],
            '/up is a 500' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['status'] = 500;
            }],
            '/up is a 200 that is not the health answer' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['health_page'] = false;
            }],
            'no version recorded' => [['versions'], static function (array &$r): void {
                $r['inproc']['versions']['fancy-seo']['changelog'] = null;
            }],
            'a scenario never observed' => [['sitemap-contract'], static function (array &$r): void {
                unset($r['inproc']['scenarios']['contract-adds-nothing']);
            }],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_step(array $steps, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($steps, $this->failed(FancySeoChecks::evaluate($run)));
    }

    public function test_every_step_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$steps]) {
            if (count($steps) === 1) {
                $alone[] = $steps[0];
            }
        }

        $this->assertSame(FancySeoChecks::STEPS, array_values(array_intersect(FancySeoChecks::STEPS, $alone)));
    }

    public function test_unknown_is_never_a_pass_and_never_a_fail(): void
    {
        // The server is not reading the seeded database: every live step is unknown.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $out = FancySeoChecks::evaluate($run);
        $this->assertSame(['head', 'json-ld', 'noindex', 'sitemap', 'llms', 'well-known', 'markdown'], $this->failed($out));
        $this->assertTrue(StepBook::onlyUnknown($out['failures']));

        // ...but a real in-process failure in a live step is still a failure.
        $run['inproc']['scenarios']['markdown-unregistered']['status'] = 200;
        $out = FancySeoChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'markdown')['unknown']);
        $this->assertFalse(StepBook::onlyUnknown($out['failures']));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], FancySeoChecks::evaluate($run)['failures']);

        $run = $this->real('good');
        $run['live']['errors'] = ['the client leg died'];
        $this->assertNotSame([], FancySeoChecks::evaluate($run)['failures']);

        $out = FancySeoChecks::evaluate([]);
        $this->assertSame(FancySeoChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_the_parsers_read_what_a_crawler_reads(): void
    {
        $head = FancySeoChecks::head('<html><head><title>A &lt;b&gt;</title><meta name="description" content="d"><meta property="og:url" content="u">'
            .'<link rel="canonical" href="c"><script type="application/ld+json" nonce="n">{"@type":"X"}</script></head></html>');
        $this->assertSame(['A <b>', 'd', 'u', 'c'], [$head['title'], $head['description'], $head['og:url'], $head['canonical']]);
        $this->assertSame([['text' => '{"@type":"X"}', 'nonce' => 'n']], $head['ld']);

        $this->assertNull(FancySeoChecks::sitemap('<urlset><url><loc>x</loc></url></urlset>'), 'a urlset outside the sitemaps.org namespace is not a sitemap');
        $this->assertNull(FancySeoChecks::sitemap('not xml'));

        $robots = FancySeoChecks::robotsGroups("User-agent: *\nAllow: /\nDisallow: /a\n\nUser-agent: B\nAllow: /\n\nSitemap: https://x.test/sitemap.xml\n");
        $this->assertSame(['*' => ['Allow: /', 'Disallow: /a'], 'B' => ['Allow: /']], $robots['groups']);
        $this->assertSame('https://x.test/sitemap.xml', $robots['sitemap']);
    }

    public function test_the_brief_names_every_check_in_order_and_the_script_every_step(): void
    {
        $brief = LaravelHostBriefs::find('fancy-seo-host-v1');
        $this->assertSame('fancy-seo', $brief['repo']);
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(FancySeoChecks::STEPS, $named[1]);

        $doc = LaravelHostScenarios::load('fancy-seo');
        $this->assertSame(array_values(array_diff(FancySeoChecks::STEPS, ['host-boots', 'versions'])), array_keys($doc['steps']));
        $ids = LaravelHostScenarios::inProcess('fancy-seo');
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertFalse(LaravelHostScenarios::hasAux('fancy-seo'));
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/laravel-host/'.self::LANE."/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
