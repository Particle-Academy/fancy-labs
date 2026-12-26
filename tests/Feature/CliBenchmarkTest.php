<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Cli\CliBriefs;
use App\Lab\Cli\CliChecks;
use App\Lab\Cli\CliFixture;
use App\Lab\Cli\CliPackages;
use App\Lab\Cli\CliRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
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
use RuntimeException;
use Tests\TestCase;

/**
 * `cli`: the candidate fancy-cli, packed from its commit, run in a scratch
 * Vite + React project against a loopback registry served from the committed
 * snapshot (lanes/cli/registry): init, add for a simple component, one with
 * shared lib files, one with npm dependencies, a media Channel component and a
 * flow node, a re-run that must keep a local edit, --overwrite, an unknown
 * slug, and a build of the app from what was vendored.
 *
 * The two driver results under tests/Fixtures/cli are REAL runs of
 * lanes/cli/driver.mjs: 0.9.1 (the release this benchmark was built for) and
 * the published 0.9.0, which reported shared lib files it had just written as
 * "Skipped existing file(s)". The second is the proof the checks can tell the
 * difference; a check that passes both proves nothing.
 *
 * The run itself is the benchmark (`lab:run cli-vendor-v1 --review-policy=checks`).
 */
final class CliBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_0_9_1_run_passes_every_step(): void
    {
        $out = CliChecks::evaluate($this->real('0.9.1'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(CliChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(CliChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_real_0_9_0_run_fails_on_its_skip_counts_and_its_help_text_and_nowhere_else(): void
    {
        $out = CliChecks::evaluate($this->real('0.9.0'));

        $failed = array_values(array_map(static fn (array $s): string => $s['call'], array_filter($out['steps'], static fn (array $s): bool => ! $s['pass'])));
        $this->assertSame(['help-names-the-kit', 'add-shared-lib', 'add-npm-deps', 'add-media-channel'], $failed);

        $media = $this->step($out, 'add-media-channel');
        $this->assertStringContainsString('skipped 97', implode(' ', $media['problems']));
        $this->assertStringContainsString('33', implode(' ', $media['problems']));
    }

    public function test_a_file_the_cli_reported_but_did_not_write_fails_its_step(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'][0]['disk']['missing'] = ['src/components/fancy/skip-link/index.ts'];

        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-simple')['pass']);
    }

    public function test_written_bytes_that_differ_from_the_registry_fail(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'][1]['disk']['differs'] = ['src/components/fancy/lib/utils/cn.ts'];

        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-shared-lib')['pass']);
    }

    public function test_a_written_list_that_disagrees_with_its_own_count_fails(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'][2]['observed']['written_count'] = 13;

        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-npm-deps')['pass']);
    }

    public function test_the_install_command_must_name_exactly_the_closures_dependencies(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'][2]['observed']['install'] = 'npm install tailwind-merge';
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-npm-deps')['pass'], 'a dependency dropped');

        $run = $this->real('0.9.1');
        $run['steps'][2]['observed']['install'] = null;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-npm-deps')['pass'], 'no install command at all');

        $run = $this->real('0.9.1');
        $run['steps'][0]['observed']['install'] = 'npm install left-pad';
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-simple')['pass'], 'an item with no dependencies asks for one');
    }

    public function test_a_skipped_file_that_changed_fails(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'][3]['disk']['changed_skipped'] = ['src/components/fancy/lib/utils/cn.ts'];

        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-media-channel')['pass']);
    }

    public function test_a_flow_node_must_land_its_ui_and_js_and_no_php_on_a_js_backend(): void
    {
        $run = $this->real('0.9.1');
        $node = array_search('add-flow-node', array_column($run['steps'], 'name'), true);
        $run['steps'][$node]['disk']['php'] = ['app/Flow/Nodes/UiEffect/UiEffect.php'];
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-flow-node')['pass']);

        $run = $this->real('0.9.1');
        array_pop($run['steps'][$node]['observed']['written']);
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'add-flow-node')['pass']);
    }

    public function test_a_rerun_must_keep_a_local_edit_and_overwrite_must_restore_it(): void
    {
        $run = $this->real('0.9.1');
        $rerun = array_search('rerun-keeps-edits', array_column($run['steps'], 'name'), true);
        $run['steps'][$rerun]['edited']['kept'] = false;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'rerun-keeps-edits')['pass']);

        $run = $this->real('0.9.1');
        $run['steps'][$rerun]['observed']['nothing_new'] = false;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'rerun-keeps-edits')['pass'], 'a re-run that wrote nothing says so');

        $run = $this->real('0.9.1');
        $run['steps'][$rerun + 1]['edited']['restored'] = false;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'overwrite-restores')['pass']);
    }

    public function test_an_unknown_slug_must_fail_non_zero_name_the_slug_print_no_stack_and_touch_nothing(): void
    {
        foreach (['exit' => 0, 'names_slug' => false, 'says_not_found' => false, 'stack_trace' => true, 'tree_unchanged' => false] as $field => $bad) {
            $run = $this->real('0.9.1');
            $i = array_search('unknown-slug-fails-cleanly', array_column($run['steps'], 'name'), true);
            $run['steps'][$i]['observed'][$field] = $bad;
            $this->assertFalse($this->step(CliChecks::evaluate($run), 'unknown-slug-fails-cleanly')['pass'], $field);
        }
    }

    public function test_the_app_must_build_and_hold_every_vendored_component(): void
    {
        $run = $this->real('0.9.1');
        $run['build']['exit'] = 1;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'app-builds')['pass']);

        $run = $this->real('0.9.1');
        $run['build']['markers']['ChannelGuide'] = false;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'app-builds')['pass']);

        $run = $this->real('0.9.1');
        $run['build'] = null;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'app-builds')['pass']);
    }

    public function test_the_help_must_name_the_kit_and_the_version_must_be_the_candidates(): void
    {
        $run = $this->real('0.9.1');
        $run['version']['value'] = '0.9.0';
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'help-names-the-kit')['pass']);

        $run = $this->real('0.9.1');
        $run['init']['config_written'] = false;
        $this->assertFalse($this->step(CliChecks::evaluate($run), 'init-writes-config')['pass']);
    }

    public function test_a_step_the_driver_never_ran_fails_and_a_driver_error_fails(): void
    {
        $run = $this->real('0.9.1');
        $run['steps'] = array_values(array_filter($run['steps'], static fn (array $s): bool => $s['name'] !== 'add-media-channel'));
        $out = CliChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'add-media-channel')['pass']);
        $this->assertStringContainsString('never ran', implode(' ', $this->step($out, 'add-media-channel')['problems']));

        $run = $this->real('0.9.1');
        $run['errors'] = ['Error: boom'];
        $this->assertContains('driver', array_column(CliChecks::evaluate($run)['failures'], 'check'));
    }

    // -------------------------------------------------- candidates and fixture

    public function test_the_lab_knows_the_cli_goes_only_into_its_fixture(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => 'fancy-cli', 'repo' => 'fancy-ui-cli'], (new CandidateInstaller)->resolve('fancy-ui-cli'));
        $this->assertSame(['fixture'], array_column(CliPackages::all(), 'target'));
    }

    public function test_the_fixture_refuses_without_the_candidate_and_keys_on_what_it_installs(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $fixture = new CliFixture($root);

        try {
            $fixture->ensure();
            $this->fail('built a fixture with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-ui-cli', $e->getMessage());
        }

        $state = ['fancy-ui-cli' => ['ecosystem' => 'npm', 'name' => 'fancy-cli', 'kind' => 'fixture-tarball', 'commit' => str_repeat('a', 40),
            'tarball' => $root.'/fancy-cli-0.9.1.tgz', 'integrity' => 'sha512-one', 'version' => '0.9.1']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = $fixture->key();
        $this->assertSame('0.9.1', $fixture->candidate()['version']);

        $state['fancy-ui-cli']['integrity'] = 'sha512-two';
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, $fixture->key(), 'another tarball is another fixture');
    }

    public function test_the_cli_is_credited_to_its_repo_at_the_packed_commit_only_when_the_installed_tarball_is_the_packed_one(): void
    {
        $dir = $this->tempDir();
        $candidate = ['name' => 'fancy-cli', 'commit' => str_repeat('c', 40), 'integrity' => 'sha512-packed', 'version' => '0.9.1'];
        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/fancy-cli' => ['version' => '0.9.1', 'integrity' => 'sha512-packed']]]));
        File::ensureDirectoryExists($dir.'/node_modules/fancy-cli');
        File::put($dir.'/node_modules/fancy-cli/package.json', json_encode(['name' => 'fancy-cli', 'version' => '0.9.1',
            'repository' => ['type' => 'git', 'url' => 'git+https://github.com/Particle-Academy/fancy-ui-cli.git']]));

        $used = CliRunner::credit($dir, $candidate, '0.9.1');
        $this->assertSame([['fancy-ui-cli', 'fancy-cli', 'npm', '0.9.1', str_repeat('c', 40)]],
            array_map(static fn (array $u): array => [$u['repo'], $u['name'], $u['ecosystem'], $u['version'], $u['reference']], $used));

        try {
            CliRunner::credit($dir, $candidate, '0.9.0');
            $this->fail('credited a CLI that reported another version than the one installed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('0.9.0', $e->getMessage());
        }

        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/fancy-cli' => ['version' => '0.9.1', 'integrity' => 'sha512-other']]]));
        $this->expectException(RuntimeException::class);
        CliRunner::credit($dir, $candidate, '0.9.1');
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_cli_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('cli', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(CliRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(CliRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = CliBriefs::find('cli-vendor-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        // Requested, not given: approving is a decision, made by lab:agent-approve under q_0c6611d8.
        $this->assertSame([TestSpec::LAB_SITES, 'cli', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, CliRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy-cli', 'releases fancy-cli 0.9.1');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CliRunner::REFERENCE], 'model');
        $report = (new CliRunner($this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('cli', $report->toArray()['kind']);

        // Last: queueing a model lane makes the test able to spend, which (rightly)
        // hands an agent's approval back to a person.
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new CliRunner($this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_cli_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'cli']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_cli_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CliRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('cli-vendor-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'help-names-the-kit', 'by' => 'cli', 'pass' => true, 'problems' => [], 'text' => 'fancy-cli v0.9.1']]], [], 'cli');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (CliRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(CliRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('cli', $data['kind']);
            $this->assertSame('help-names-the-kit', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Cli', CliSurfaces::WRITERS);
        $this->assertContains('lanes/cli', CliSurfaces::WRITERS);
    }

    public function test_the_snapshot_serves_every_item_the_driver_adds_and_says_where_it_came_from(): void
    {
        $source = json_decode((string) file_get_contents(base_path('lanes/cli/registry/SOURCE.json')), true);
        $this->assertSame(['skip-link', 'select', 'button', 'channel-guide'], $source['requested']);
        $this->assertSame(['@particle-academy/ui_effect'], $source['nodes']);
        foreach ($source['items'] as $name) {
            $item = json_decode((string) file_get_contents(base_path("lanes/cli/registry/r/{$name}.json")), true);
            $this->assertSame($name, $item['name']);
            foreach ($item['registryDependencies'] as $dep) {
                $this->assertContains($dep, $source['items'], "{$name} needs {$dep}, which the snapshot does not serve");
            }
        }
    }

    // ----------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function real(string $version): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/cli/driver-result-{$version}.json")), true, 512, JSON_THROW_ON_ERROR);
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
        $row = (new LabTests)->findBySlug('cli-vendor-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('cli-vendor-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function fixtureThatMustNotBuild(): CliFixture
    {
        return new class extends CliFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/cli-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
