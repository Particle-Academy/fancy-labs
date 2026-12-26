<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Template\TemplateBriefs;
use App\Lab\Template\TemplateChecks;
use App\Lab\Template\TemplateHost;
use App\Lab\Template\TemplatePackages;
use App\Lab\Template\TemplateRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * `template`: a quote with a page per pricing model, rendered through the
 * candidate fancy-template and written by fine-print, in a Composer host built
 * as a consumer installs both. The repeating section is a `$spread` (a page
 * break not before the first model, a heading, a lines table whose rows are a
 * nested `$each`, a subtotal), and the template carries a builder's `editor`
 * source that must come through untouched.
 *
 * The two driver results under tests/Fixtures/template are REAL runs of
 * lanes/template/quote.php: fancy-template at fd92852 (0.5.0, the release this
 * benchmark was built for) and the published 0.4.0, which has neither `$spread`
 * nor `editor`. The second is the proof the checks can tell the difference:
 * a check that passes both proves nothing. The control step (a plain `$each`
 * table, which every release renders) passes on both, so 0.4.0 fails on the
 * spread and editor checks and nowhere else.
 *
 * The run itself is the benchmark (`lab:run template-quote-v1 --review-policy=checks`).
 */
final class TemplateBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_0_5_0_run_passes_every_step(): void
    {
        $out = TemplateChecks::evaluate($this->real('0.5.0'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(TemplateChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(TemplateChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_real_0_4_0_run_fails_every_spread_and_editor_check_and_passes_the_control(): void
    {
        $out = TemplateChecks::evaluate($this->real('0.4.0'));

        $passed = array_values(array_map(static fn (array $s): string => $s['call'], array_filter($out['steps'], static fn (array $s): bool => $s['pass'])));
        $this->assertSame(['candidate-loaded', 'control-each'], $passed);
        $this->assertFalse($this->step($out, 'spread-alone')['pass']);
        $this->assertStringContainsString('DIRECTIVE_UNKNOWN', implode(' ', $this->step($out, 'spread-alone')['problems']));
    }

    public function test_a_step_the_driver_never_observed_fails_and_a_driver_error_fails(): void
    {
        $run = $this->real('0.5.0');
        unset($run['observations']['tables']);
        $out = TemplateChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'tables')['pass']);
        $this->assertStringContainsString('never observed', implode(' ', $this->step($out, 'tables')['problems']));

        $run = $this->real('0.5.0');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], TemplateChecks::evaluate($run)['failures']);
    }

    public function test_a_wrong_value_fails_only_its_own_step(): void
    {
        $run = $this->real('0.5.0');
        $run['observations']['paragraphs'][1] = 'Subtotal: $1,750';

        $failed = array_column(array_filter(TemplateChecks::evaluate($run)['steps'], static fn (array $s): bool => ! $s['pass']), 'call');
        $this->assertSame(['paragraphs'], array_values($failed));
    }

    public function test_the_page_checks_read_the_written_pdf_not_the_json(): void
    {
        // A page break that landed one model late: the JSON checks still pass,
        // the pages do not.
        $run = $this->real('0.5.0');
        $pages = $run['observations']['read-back']['pages'];
        $run['observations']['read-back'] = ['pageCount' => 2, 'pages' => [$pages[0]."\n".$pages[1], $pages[2]]];

        $failed = array_column(array_filter(TemplateChecks::evaluate($run)['steps'], static fn (array $s): bool => ! $s['pass']), 'call');
        $this->assertSame(['page-count', 'page-per-model'], array_values($failed));

        $run = $this->real('0.5.0');
        $run['observations']['read-back']['pages'][1] = str_replace('-$50.00', '$-50.00', $run['observations']['read-back']['pages'][1]);
        $this->assertFalse($this->step(TemplateChecks::evaluate($run), 'money-on-the-page')['pass']);
    }

    public function test_an_editor_that_was_changed_or_leaked_into_the_output_fails(): void
    {
        foreach ([['unchanged' => false], ['in_output' => true], ['rendered' => false]] as $change) {
            $run = $this->real('0.5.0');
            $run['observations']['editor-untouched'] = $change + $run['observations']['editor-untouched'];

            $this->assertFalse($this->step(TemplateChecks::evaluate($run), 'editor-untouched')['pass'], json_encode($change));
        }
    }

    public function test_the_run_must_name_the_version_it_installed(): void
    {
        $run = $this->real('0.5.0');
        $run['version'] = '';

        $this->assertFalse($this->step(TemplateChecks::evaluate($run), 'candidate-loaded')['pass']);
    }

    // -------------------------------------------------- candidates and host

    public function test_the_lab_knows_fancy_template_goes_only_into_the_host(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'repo' => 'fancy-template'],
            (new CandidateInstaller)->resolve('fancy-template'));
        $this->assertSame(['fancy-template'], TemplatePackages::hostRepos());
        $this->assertSame(['fancy-template'], TemplateRunner::MUST_LOAD);
    }

    public function test_the_host_refuses_without_the_candidate_and_keys_on_what_it_installs(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $host = new TemplateHost($root);

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-template', $e->getMessage());
        }

        $state = ['fancy-template' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'kind' => 'host-path',
            'path' => $root.'/tree-a', 'commit' => str_repeat('a', 40), 'version' => '0.5.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = (new TemplateHost($root))->key();
        $this->assertSame(['fancy-template'], array_keys($host->candidates()));

        $state['fancy-template']['commit'] = str_repeat('b', 40);
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, (new TemplateHost($root))->key(), 'another commit is another host');
        $this->assertSame(str_repeat('b', 40), (new TemplateHost($root))->labCandidatesRecord()['fancy-template']['commit']);
    }

    public function test_the_candidate_is_required_at_its_release_version(): void
    {
        $this->assertSame('dev-main as 0.5.0', TemplateHost::requireConstraint(['version' => '0.5.0']));
        $this->assertSame('dev-main', TemplateHost::requireConstraint(['version' => null]));
    }

    public function test_the_runner_refuses_without_the_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.template.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateRunner::REFERENCE], 'checks');

        $report = (new TemplateRunner(new TemplateHost($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-template', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_template_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('template', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(TemplateRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(TemplateRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = TemplateBriefs::find('template-quote-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'template', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, TemplateRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-template 0.5.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateRunner::REFERENCE], 'model');
        $report = (new TemplateRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('template', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new TemplateRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_template_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'template']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_template_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('template-quote-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'inspect-clean', 'by' => 'php', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'template');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (TemplateRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(TemplateRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('template', $data['kind']);
            $this->assertSame('inspect-clean', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Template', CliSurfaces::WRITERS);
        $this->assertContains('lanes/template', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function real(string $version): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/template/quote-result-{$version}.json")), true, 512, JSON_THROW_ON_ERROR);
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
        $row = (new LabTests)->findBySlug('template-quote-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('template-quote-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): TemplateHost
    {
        return new class extends TemplateHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/template-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
