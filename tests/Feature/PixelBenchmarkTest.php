<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Pixel\PixelBriefs;
use App\Lab\Pixel\PixelChecks;
use App\Lab\Pixel\PixelFixture;
use App\Lab\Pixel\PixelHost;
use App\Lab\Pixel\PixelPackages;
use App\Lab\Pixel\PixelRunner;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * `pixel`: the Fancy verification badge and its beacon, embedded on a host page
 * in a real browser exactly as a consumer embeds them (the candidate
 * fancy-pixel's own `<script>` global build, its `data-*` attributes and its
 * `fancyPixelQ` queue), with a collector standing in for the ingestion host,
 * and the candidate fancy-heuristics' HeuristicsPixelDetector asked whether it
 * recognises what the browser showed.
 *
 * The three runs under tests/Fixtures/pixel are REAL runs of
 * lanes/pixel/driver.mjs and lanes/pixel/detect.php:
 *
 * - `main`: fancy-pixel at 41b2af9 (main, the badge says "Powered by Fancy")
 *   with fancy-heuristics at 0fa1434 (main, both wordmarks detected);
 * - `pixel-0.4.0`: the PUBLISHED fancy-pixel 0.4.0, which still says
 *   "Powered by Fancy UI", with fancy-heuristics main;
 * - `heuristics-0.6.0`: fancy-pixel main with the PUBLISHED fancy-heuristics
 *   0.6.0, whose wordmark rule knows only "Powered by Fancy UI".
 *
 * The second and third are the proof the checks discriminate: a check that
 * passes every version proves nothing. Each fails on exactly the change it
 * guards and nowhere else.
 *
 * The run itself is the benchmark (`lab:run pixel-badge-v1 --review-policy=checks`).
 */
final class PixelBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_main_run_passes_every_step(): void
    {
        $out = $this->evaluate($this->real('main'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(PixelChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(PixelChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_published_fancy_pixel_0_4_0_fails_the_wordmark_and_nothing_else(): void
    {
        $run = $this->real('pixel-0.4.0');
        // The tarball npm serves as 0.4.0 (its integrity is the registry's), not a rebuild.
        $this->assertSame('0.4.0', $run['driver']['version']);
        $this->assertSame('sha512-xE+/qL7D+89+7zmr23f/xF5UUvRJSkTRIk/PVnbm5oDtUOOjM+H8VjdPlJ6Ip+EtfhTLInx3xMDVVoKYakZOSw==', $run['provenance']['fancy-pixel']['integrity']);

        $out = $this->evaluate($run);
        $this->assertSame(['wordmark', 'accessible-name'], $this->failed($out));
        $this->assertStringContainsString('Powered by Fancy UI', implode(' ', $this->step($out, 'wordmark')['problems']));
    }

    public function test_the_published_fancy_heuristics_0_6_0_fails_the_current_wordmark_and_nothing_else(): void
    {
        $run = $this->real('heuristics-0.6.0');
        // v0.6.0's tag commit, the code Packagist serves as 0.6.0.
        $this->assertSame('629c51317cc0d83eb21d8289ed8c7e4a2a1d6981', $run['provenance']['fancy-heuristics']['commit']);

        $this->assertSame(['detector-current'], $this->failed($this->evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the driver or the detector recorded; each
     * must fail exactly the check that guards it.
     *
     * @return array<string, array{0:string, 1:callable}>
     */
    public static function mutants(): array
    {
        $requests = static fn (array &$r, callable $keep) => $r['driver']['observations']['requests'] = array_values(array_filter($r['driver']['observations']['requests'], $keep));

        return [
            'served bundle differs' => ['candidate-loaded', static function (array &$r): void {
                $r['driver']['bundle']['served_sha256'] = str_repeat('0', 64);
            }],
            'no heuristics version' => ['candidate-loaded', static function (array &$r): void {
                $r['detection']['reference'] = '';
            }],
            'two pixels mounted' => ['embed-mounted', static function (array &$r): void {
                $r['driver']['observations']['embed']['hosts'] = 2;
            }],
            'a closed shadow root' => ['embed-mounted', static function (array &$r): void {
                $r['driver']['observations']['embed']['shadow'] = null;
            }],
            'a page error' => ['embed-mounted', static function (array &$r): void {
                $r['driver']['observations']['embed']['page_errors'] = ['TypeError: x'];
            }],
            'the old wordmark' => ['wordmark', static function (array &$r): void {
                $r['driver']['observations']['wordmark']['text'] = 'Powered by Fancy UI';
            }],
            'a different name' => ['wordmark', static function (array &$r): void {
                $r['driver']['observations']['wordmark']['name'] = 'Fancy Dev Kit';
            }],
            'one old label' => ['accessible-name', static function (array &$r): void {
                $r['driver']['observations']['labels']['mark'] = 'Powered by Fancy UI';
            }],
            'a label missing' => ['accessible-name', static function (array &$r): void {
                unset($r['driver']['observations']['labels']['beacon']);
            }],
            'a beacon without its dot' => ['styles', static function (array &$r): void {
                $r['driver']['observations']['styles']['beacon']['dot'] = false;
            }],
            'a mark outside its slot' => ['styles', static function (array &$r): void {
                $r['driver']['observations']['styles']['mark']['in_slot'] = false;
            }],
            'a mark with text' => ['styles', static function (array &$r): void {
                $r['driver']['observations']['styles']['mark']['text'] = 'Fancy';
            }],
            'a zero-size badge' => ['styles', static function (array &$r): void {
                $r['driver']['observations']['styles']['badge']['width'] = 0;
            }],
            'one shown event missing' => ['shown-event', static function (array &$r): void {
                array_pop($r['driver']['observations']['shown']);
            }],
            'a shown event twice' => ['shown-event', static function (array &$r): void {
                $r['driver']['observations']['shown'][] = $r['driver']['observations']['shown'][0];
            }],
            'never confirmed visible' => ['liveness-beacon', static function (array &$r) use ($requests): void {
                $requests($r, static fn (array $q): bool => ! ($q['phase'] === 'embed' && $q['path'] === '/heuristics/pixel' && ($q['body']['visible'] ?? null) === true));
            }],
            'a beacon with an extra field' => ['liveness-beacon', static function (array &$r): void {
                foreach ($r['driver']['observations']['requests'] as &$q) {
                    if ($q['phase'] === 'embed' && $q['path'] === '/heuristics/pixel') {
                        $q['body']['email'] = 'someone@example.test';
                        break;
                    }
                }
            }],
            'no click recorded' => ['analytics-collect', static function (array &$r): void {
                foreach ($r['driver']['observations']['requests'] as &$q) {
                    if ($q['path'] === '/heuristics/collect') {
                        $q['body']['events'] = array_values(array_filter($q['body']['events'], static fn (array $e): bool => $e['name'] !== 'ui.activate'));
                    }
                }
            }],
            'collected without consent' => ['consent-denied', static function (array &$r): void {
                $r['driver']['observations']['requests'][] = ['phase' => 'denied', 'method' => 'POST', 'path' => '/heuristics/collect', 'content_type' => 'application/json',
                    'body' => ['schemaVersion' => 2, 'siteKey' => 'lab-denied', 'events' => []]];
            }],
            'the denied page never clicked' => ['consent-denied', static function (array &$r): void {
                $r['driver']['observations']['denied']['clicked'] = false;
            }],
            'a badge-only pixel phoned home' => ['badge-only-silent', static function (array &$r): void {
                $r['driver']['observations']['requests'][] = ['phase' => 'styles', 'method' => 'POST', 'path' => '/heuristics/pixel', 'content_type' => 'application/json',
                    'body' => ['siteKey' => 'lab-badge']];
            }],
            'current wordmark refused' => ['detector-current', static function (array &$r): void {
                $r['detection']['verdicts']['current'] = false;
            }],
            'rendered wordmark refused' => ['detector-current', static function (array &$r): void {
                $r['detection']['verdicts']['rendered'] = false;
            }],
            'legacy wordmark refused' => ['detector-legacy', static function (array &$r): void {
                $r['detection']['verdicts']['legacy'] = false;
            }],
            'another Fancy brand accepted' => ['detector-discriminates', static function (array &$r): void {
                $r['detection']['verdicts']['other_brand'] = true;
            }],
            'the embed page not detected' => ['detector-discriminates', static function (array &$r): void {
                $r['detection']['verdicts']['page'] = false;
            }],
        ];
    }

    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_own_check(string $check, callable $mutate): void
    {
        $run = $this->real('main');
        $mutate($run);

        $this->assertSame([$check], $this->failed($this->evaluate($run)));
    }

    public function test_a_step_never_observed_fails_and_a_driver_or_detector_error_fails(): void
    {
        $run = $this->real('main');
        unset($run['driver']['observations']['styles']);
        $out = $this->evaluate($run);
        $this->assertFalse($this->step($out, 'styles')['pass']);
        $this->assertStringContainsString('never observed', implode(' ', $this->step($out, 'styles')['problems']));
        // With no styles observed, "the badge-only page sent nothing" is vacuous, so it fails too.
        $this->assertFalse($this->step($out, 'badge-only-silent')['pass']);

        $run = $this->real('main');
        unset($run['detection']['verdicts']);
        $this->assertFalse($this->step($this->evaluate($run), 'detector-current')['pass']);

        foreach (['driver', 'detection'] as $who) {
            $run = $this->real('main');
            $run[$who]['errors'] = ['RuntimeException: boom'];
            $this->assertNotSame([], $this->evaluate($run)['failures'], $who);
        }
    }

    public function test_an_empty_run_passes_nothing(): void
    {
        $out = PixelChecks::evaluate([], []);

        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    // -------------------------------------------------- candidates and host

    public function test_the_lab_knows_where_each_package_goes(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-pixel', 'repo' => 'fancy-pixel'],
            (new CandidateInstaller)->resolve('fancy-pixel'));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-heuristics', 'repo' => 'fancy-heuristics'],
            (new CandidateInstaller)->resolve('fancy-heuristics'));
        $this->assertSame(['fancy-heuristics'], PixelPackages::hostRepos());
        $this->assertSame('fixture', PixelPackages::find('fancy-pixel')['target']);
        $this->assertSame(['fancy-pixel', 'fancy-heuristics'], PixelRunner::MUST_LOAD);
    }

    public function test_the_host_refuses_without_the_candidate_and_keys_on_what_it_installs(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $host = new PixelHost($root);

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-heuristics', $e->getMessage());
        }

        $state = ['fancy-heuristics' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-heuristics', 'kind' => 'host-path',
            'path' => $root.'/tree-a', 'commit' => str_repeat('a', 40), 'version' => '0.6.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = (new PixelHost($root))->key();

        $state['fancy-heuristics']['commit'] = str_repeat('b', 40);
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, (new PixelHost($root))->key(), 'another commit is another host');
        $this->assertSame('dev-main as 0.6.0', PixelHost::requireConstraint(['version' => '0.6.0']));
    }

    public function test_the_fixture_refuses_without_the_candidate_and_keys_on_its_integrity(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);

        try {
            (new PixelFixture($root))->ensure();
            $this->fail('built a fixture with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-pixel', $e->getMessage());
        }

        $state = ['fancy-pixel' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-pixel', 'kind' => 'fixture-tarball',
            'tarball' => $root.'/a.tgz', 'integrity' => 'sha512-a', 'commit' => str_repeat('a', 40), 'version' => '0.4.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = (new PixelFixture($root))->key();
        $state['fancy-pixel']['integrity'] = 'sha512-b';
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, (new PixelFixture($root))->key(), 'another tarball is another fixture');
    }

    public function test_the_runner_refuses_without_the_candidates(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.pixel.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => PixelRunner::REFERENCE], 'checks');

        $report = (new PixelRunner(new PixelHost($root), new PixelFixture($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-pixel', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_pixel_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('pixel', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(PixelRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(PixelRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = PixelBriefs::find('pixel-badge-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'pixel', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, PixelRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-pixel 0.5.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => PixelRunner::REFERENCE], 'model');
        $report = (new PixelRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('pixel', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new PixelRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_pixel_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'pixel']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_pixel_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => PixelRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('pixel-badge-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'wordmark', 'by' => 'browser', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'pixel');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (PixelRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(PixelRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('pixel', $data['kind']);
            $this->assertSame('wordmark', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Pixel', CliSurfaces::WRITERS);
        $this->assertContains('lanes/pixel', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @param array{driver: array<string,mixed>, detection: array<string,mixed>} $run */
    private function evaluate(array $run): array
    {
        return PixelChecks::evaluate($run['driver'], $run['detection']);
    }

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array{driver: array<string,mixed>, detection: array<string,mixed>} */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/pixel/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array{steps: list<array<string,mixed>>} $out
     * @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('pixel-badge-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('pixel-badge-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): PixelHost
    {
        return new class extends PixelHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/pixel-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
