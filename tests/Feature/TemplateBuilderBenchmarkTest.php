<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Template\BuilderFixture;
use App\Lab\Template\TemplateBriefs;
use App\Lab\Template\TemplateBuilderChecks;
use App\Lab\Template\TemplateBuilderRunner;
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
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * `template-builder-v1`: a person builds a quote template from nothing in
 *
 * @particle-academy/fancy-template-ui in a headless browser, and the template
 * it saves must be what fancy-template and fine-print need, its exact preview a
 * direct render page for page.
 *
 * The two driver results under tests/Fixtures/template-builder are REAL runs of
 * lanes/template-builder/driver.mjs against the real builder, fancy-template
 * 0.5.0 and fine-print 0.8.0:
 *
 *   - run-1d623b9.json: fancy-template-ui at 1d623b9, which passes every step;
 *   - run-ad26c75-br-bug.json: fancy-template-ui at ad26c75, one commit before
 *     the fix THIS benchmark found (a cleared field's `<br>` placeholder was read
 *     as a typed line break, so the item heading compiled with a stray "\n" run
 *     before its field). It fails `repeat-spread` and nothing else, which is the
 *     proof the checks see a real defect and not only invented ones.
 *
 * The mutations below each break ONE fact and must fail exactly its own check:
 * a check that cannot fail proves nothing.
 */
final class TemplateBuilderBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_fixed_run_passes_every_step(): void
    {
        $out = TemplateBuilderChecks::evaluate($this->real('run-1d623b9'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(TemplateBuilderChecks::STEPS, array_column($out['steps'], 'call'));
    }

    public function test_the_real_run_before_the_fix_fails_only_the_repeat_check(): void
    {
        $out = TemplateBuilderChecks::evaluate($this->real('run-ad26c75-br-bug'));

        $this->assertSame(['repeat-spread'], $this->failed($out));
        $this->assertStringContainsString('item.title', implode(' ', $this->step($out, 'repeat-spread')['problems']));
    }

    /** @return iterable<string, array{0: callable(array<string,mixed>): array<string,mixed>, 1: string}> */
    public static function mutations(): iterable
    {
        $spreadAt = static function (array $r): int {
            foreach ($r['observations']['template']['document']['blocks'] as $i => $b) {
                if (($b['$spread'] ?? null) === true) {
                    return $i;
                }
            }

            return -1;
        };
        $stepAt = static function (array $r, string $name): int {
            foreach ($r['steps'] as $i => $s) {
                if ($s['name'] === $name) {
                    return $i;
                }
            }

            return -1;
        };

        yield 'a $spread without its flag' => [static function (array $r) use ($spreadAt): array {
            unset($r['observations']['template']['document']['blocks'][$spreadAt($r)]['$spread']);

            return $r;
        }, 'repeat-spread'];
        yield 'a page break that is not guarded by !$first' => [static function (array $r) use ($spreadAt): array {
            $r['observations']['template']['document']['blocks'][$spreadAt($r)]['$value'][0] = ['$if' => 'not $first', 'type' => 'pageBreak'];

            return $r;
        }, 'repeat-spread'];
        yield 'a direct render with a wrong page count' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'verify')]['count'] = 4;

            return $r;
        }, 'page-count'];
        yield 'a preview page that differs from the direct render' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'verify')]['previewPages'][1] = str_repeat('0', 64);

            return $r;
        }, 'page-for-page'];
        yield 'a draft preview where exact was due' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'exact-preview')]['mode'] = 'draft';

            return $r;
        }, 'page-count'];
        yield 'typed braces written as a token' => [static function (array $r): array {
            $runs = &$r['observations']['template']['document']['blocks'][1]['runs'];
            $runs[count($runs) - 1]['text'] = ', here is the quote you asked for. {{ not a field }}';

            return $r;
        }, 'literal-braces'];
        yield 'a staged edit applied before Accept' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'pending')]['whileStaged']['accent'] = '#AA3300';

            return $r;
        }, 'staged-edits'];
        yield 'a rejected proposal applied anyway' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'pending')]['afterAccept']['hasBreakNode'] = true;

            return $r;
        }, 'staged-edits'];
        yield 'reopening that emits a change' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'reopen')]['changes'] = 1;

            return $r;
        }, 'reopen-identical'];
        yield 'a removable required block' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'opens')]['removeDisabled'] = false;

            return $r;
        }, 'required-once'];
        yield 'a footer with a field where page numbers were due' => [static function (array $r): array {
            $r['observations']['template']['document']['page']['footer'] = ['center' => 'Page {{ quote.number }}'];

            return $r;
        }, 'letterhead'];
        yield 'a keyboard move that did nothing' => [static function (array $r) use ($stepAt): array {
            $s = &$r['steps'][$stepAt($r, 'keyboard-move')];
            $s['after'] = $s['before'];

            return $r;
        }, 'keyboard-reorder'];
        yield 'an inspect issue' => [static function (array $r) use ($stepAt): array {
            $r['steps'][$stepAt($r, 'verify')]['inspect'] = ['ok' => false, 'issues' => [['code' => 'TOKEN_UNDECLARED', 'path' => '/document/blocks/0/runs/1/text']]];

            return $r;
        }, 'inspect-clean'];
        yield 'an undeclared item field' => [static function (array $r): array {
            unset($r['observations']['template']['variables']['lines']['items']['properties']['amount']);

            return $r;
        }, 'variables'];
        yield 'a console error' => [static function (array $r): array {
            $r['console'] = ['TypeError: x is undefined'];

            return $r;
        }, 'console-clean'];
        yield 'a run that never loaded the candidate' => [static function (array $r): array {
            $r['coverage']['packages'] = array_values(array_diff($r['coverage']['packages'], ['@particle-academy/fancy-template-ui']));

            return $r;
        }, 'candidate-loaded'];
    }

    #[DataProvider('mutations')]
    public function test_each_mutation_fails_exactly_its_own_check(callable $mutate, string $check): void
    {
        $out = TemplateBuilderChecks::evaluate($mutate($this->real('run-1d623b9')));

        $this->assertSame([$check], $this->failed($out));
    }

    public function test_a_step_that_failed_in_the_browser_or_never_ran_fails_and_a_driver_error_is_reported(): void
    {
        $run = $this->real('run-1d623b9');
        $run['steps'] = array_values(array_filter($run['steps'], static fn (array $s): bool => $s['name'] !== 'reopen'));
        $out = TemplateBuilderChecks::evaluate($run);
        $this->assertStringContainsString('never observed step reopen', implode(' ', $this->step($out, 'reopen-identical')['problems']));

        $run = $this->real('run-1d623b9');
        foreach ($run['steps'] as &$s) {
            if ($s['name'] === 'verify') {
                $s['ok'] = false;
                $s['error'] = 'boom';
            }
        }
        unset($s);
        $run['errors'] = ['the driver exited 1'];
        $out = TemplateBuilderChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'page-for-page')['pass']);
        $this->assertContains('driver', array_column($out['failures'], 'check'));
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_lab_knows_fancy_template_ui_goes_only_into_the_browser_fixture(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-template-ui', 'target' => 'fixture', 'runtime' => 'node'],
            TemplatePackages::find('fancy-template-ui'));
        $this->assertSame(['fancy-template'], TemplatePackages::hostRepos());
        $this->assertSame(['fancy-template', 'fancy-template-ui'], TemplateBuilderRunner::MUST_LOAD);
    }

    public function test_the_fixture_refuses_without_the_candidate_and_keys_on_it_and_the_releases(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $fixture = new BuilderFixture($root);
        try {
            $fixture->ensure();
            $this->fail('the fixture built without a candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-template-ui', $e->getMessage());
        }

        $empty = $fixture->key();
        File::put($root.'/lab-candidates.json', json_encode(['fancy-template-ui' => ['kind' => 'fixture-tarball', 'name' => '@particle-academy/fancy-template-ui',
            'commit' => str_repeat('a', 40), 'tarball' => $root.'/x.tgz', 'integrity' => 'sha512-x', 'version' => '0.1.0']]));
        $this->assertNotSame($empty, $fixture->key());
        $this->assertSame('6.29.0', BuilderFixture::RELEASES['@particle-academy/react-fancy']);
    }

    public function test_the_brief_is_a_template_test_with_only_its_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertArrayHasKey(TemplateBuilderRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(TemplateBuilderRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        foreach (['template-quote-v1' => TemplateRunner::REFERENCE, 'template-builder-v1' => TemplateBuilderRunner::REFERENCE] as $slug => $reference) {
            $test = (new LabTests)->findBySlug(TemplateBriefs::find($slug)['slug']);
            $this->assertNotNull($test, $slug);
            $this->assertSame([TestSpec::LAB_SITES, 'template', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, $reference], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']], $slug);
        }

        $test = (new LabTests)->findBySlug('template-builder-v1');
        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-template-ui 0.1.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_the_template_runner_hands_a_builder_lane_to_the_builder_runner_and_refuses_a_model_policy(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateBuilderRunner::REFERENCE], 'model');
        $report = (new TemplateRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('template-builder lane runs with --review-policy=checks', $report->structural->reasoning);
        $this->assertSame('template', $report->toArray()['kind']);
    }

    public function test_the_builder_runner_refuses_without_the_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.template.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateBuilderRunner::REFERENCE], 'checks');

        $report = (new TemplateBuilderRunner(new TemplateHost($root), new BuilderFixture($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-template-ui', $report->structural->reasoning);
    }

    public function test_every_file_a_builder_lane_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateBuilderRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('template-builder-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'page-for-page', 'by' => 'php', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'template');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach ([...TemplateBuilderRunner::FILES, 'previews/'.str_repeat('a', 64).'.pdf', 'screenshots/builder.png'] as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('lanes/template-builder', CliSurfaces::WRITERS);
    }

    public function test_a_builder_lane_is_credited_with_the_npm_packages_its_browser_ran(): void
    {
        // Found by the first live run (1093): the runner reported fancy-template-ui
        // at its commit in used_packages, but the lane's `used` column kept only
        // the PHP packages, so lab:certify said no run had used the builder.
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => TemplateBuilderRunner::REFERENCE], 'checks');
        $ui = ['repo' => 'fancy-template-ui', 'name' => '@particle-academy/fancy-template-ui', 'ecosystem' => 'npm', 'version' => '0.1.0', 'reference' => str_repeat('3', 40)];

        $used = (new \ReflectionMethod(RunLaneJob::class, 'used'))->invoke(new RunLaneJob($laneId), ['instrument' => TemplateRunner::KIND], ['used_packages' => [$ui]]);

        $this->assertContains($ui, $used);
        $this->assertContains(TemplateRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
    }

    // ----------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/template-builder/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array{steps: list<array<string,mixed>>} $out
     * @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_map(static fn (array $s): string => $s['call'], array_filter($out['steps'], static fn (array $s): bool => ! $s['pass'])));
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
        $row = (new LabTests)->findBySlug('template-builder-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('template-builder-v1');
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
        $dir = storage_path('framework/testing/template-builder-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
