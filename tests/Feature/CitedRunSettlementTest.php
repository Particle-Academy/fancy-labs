<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\KnownRed;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FindingsFixture;
use Tests\TestCase;

final class CitedRunSettlementTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        FindingsFixture::install();
        foreach (['lab_known_red_events', 'lab_known_red', 'lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_benchmark_tests', 'lab_benchmarks', 'lab_test_lanes', 'lab_tests'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_an_unfinished_cited_run_is_not_hidden_by_a_later_other_commit(): void
    {
        $test = $this->site();
        [$run, $ids] = $this->runRows($test, 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'running', null],
        ], 'running');
        $this->runRows($test, 'react-fancy', [
            ['reference', 'clean', self::OTHER], ['model', 'clean', self::OTHER],
        ]);
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'running');
    }

    public function test_a_counted_running_lane_refuses_even_when_the_parent_says_done(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'running', null],
        ]);
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'running');
    }

    public function test_a_failed_unmeasured_applicable_sibling_cannot_disappear_beside_a_clean_lane(): void
    {
        [$run] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        $this->refused('react-fancy', $run, 'unmeasured', 'failed');
    }

    public function test_a_queued_counted_reference_refuses_cms_even_while_models_are_excluded(): void
    {
        [$run, $ids] = $this->runRows($this->site(page: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'queued', null], ['model', 'running', null],
        ], 'running');
        $this->refused('fancy-cms', $run, 'lane '.$ids[1], 'queued');
    }

    public function test_a_lane_listed_in_the_run_order_but_missing_from_rows_refuses(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->delete();
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'missing');
    }

    public function test_an_unfinished_parent_with_no_unsettled_lane_is_inconsistent(): void
    {
        [$run] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ], 'running');
        $this->refused('react-fancy', $run, 'inconsistent', 'running');
    }

    public function test_cms_can_cite_settled_references_while_only_an_excluded_model_is_running(): void
    {
        [$run] = $this->runRows($this->site(page: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'clean', self::COMMIT], ['model', 'running', null],
        ], 'running');
        $this->accepted('fancy-cms', $run);
    }

    public function test_cms_can_cite_settled_references_while_only_an_excluded_model_is_queued(): void
    {
        [$run] = $this->runRows($this->site(page: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'clean', self::COMMIT], ['model', 'queued', null],
        ], 'running');
        $this->accepted('fancy-cms', $run);
    }

    public function test_an_explicitly_measured_other_commit_does_not_become_a_failure_on_this_commit(): void
    {
        [$run] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', self::OTHER],
        ]);
        $this->accepted('react-fancy', $run);
    }

    public function test_an_explicitly_measured_other_package_does_not_become_an_unmeasured_sibling(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['used' => json_encode($this->use('fancy-query', self::OTHER))]);
        $this->accepted('react-fancy', $run);
    }

    public function test_a_completed_counted_run_still_certifies_normally(): void
    {
        [$run] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        $this->accepted('react-fancy', $run);
    }

    public function test_an_excluded_failed_model_without_measurements_does_not_block_cms(): void
    {
        [$run] = $this->runRows($this->site(page: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        $this->accepted('fancy-cms', $run);
    }

    public function test_a_structural_pass_is_preserved_for_an_unmeasured_failed_cms_reference(): void
    {
        [$run, $ids] = $this->runRows($this->site(page: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'failed', null], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['structural_outcome' => 'pass']);
        $this->accepted('fancy-cms', $run);
    }

    public function test_a_specimen_that_caught_its_plant_is_preserved_without_sibling_measurements(): void
    {
        [$run, $ids] = $this->runRows($this->site(page: true, specimen: true), 'fancy-cms', [
            ['reference', 'clean', self::COMMIT], ['reference', 'failed', null], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['report' => json_encode([
            'checks' => [['code' => 'contrast', 'severity' => 'error', 'message' => 'The planted contrast defect was caught.']],
            'site' => ['gates_hit' => []],
        ])]);
        $this->accepted('fancy-cms', $run);
    }

    public function test_an_unlisted_but_present_counted_lane_cannot_hide_from_settlement(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'queued', null],
        ]);
        DB::table('lab_runs')->where('id', $run)->update(['lane_order' => json_encode([$ids[0]])]);
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'queued');
    }

    public function test_a_known_red_citation_cannot_hide_its_unsettled_counted_lane(): void
    {
        $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        $known = $this->site();
        [$run, $ids] = $this->runRows($known, 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'running', null],
        ], 'running');
        (new KnownRed)->mark($known['id'], 'S11', 'Known finding fixture.');
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'running');
    }

    public function test_an_unmeasured_failed_lane_without_a_loading_path_does_not_block_this_package(): void
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'documents', title: 'Separate writer runtimes', brief: 'b', structural: 's', semantic: 'm', kind: 'workbook'), 'operator');
        (new TestLanes)->replace($test['id'], [
            ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5'],
            ['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-haiku-5-5'],
        ]);
        $tests->requestApproval($test['id']);
        $test = $tests->approve($test['id']);
        [$run] = $this->runRows($test, 'holy-sheet', [
            ['model', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        $this->accepted('holy-sheet', $run);
    }

    #[DataProvider('invalidOrders')]
    public function test_an_invalid_run_lane_order_refuses(string $order): void
    {
        [$run] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        DB::table('lab_runs')->where('id', $run)->update(['lane_order' => $order]);
        $this->refused('react-fancy', $run, 'lane order');
    }

    public static function invalidOrders(): array
    {
        return ['object' => ['{}'], 'not JSON' => ['not-json'], 'non-id entry' => ['["missing"]']];
    }

    public function test_an_unlinked_failed_counted_row_cannot_disappear(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['test_lane_id' => null]);
        $this->refused('react-fancy', $run, 'unmeasured', 'failed');
    }

    public function test_an_incomplete_requirement_cannot_disappear_beside_another_passing_test(): void
    {
        $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'queued', null],
        ], 'running');
        $this->refused('react-fancy', $run, 'lane '.$ids[1], 'queued');
    }

    public function test_an_unlinked_failed_row_measuring_this_commit_still_blocks_its_cited_run(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', self::COMMIT],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['test_lane_id' => null]);
        $this->refused('react-fancy', $run, 'failed', self::COMMIT);
    }

    public function test_an_unlinked_row_measuring_another_commit_stays_out_of_this_commit(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', self::OTHER],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['test_lane_id' => null]);
        $this->accepted('react-fancy', $run);
    }

    public function test_an_unlinked_row_measuring_another_package_stays_out_of_this_commit(): void
    {
        [$run, $ids] = $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['test_lane_id' => null, 'used' => json_encode($this->use('fancy-query', self::OTHER))]);
        $this->accepted('react-fancy', $run);
    }

    public function test_a_known_red_citation_cannot_drop_an_unlinked_unexplained_failure(): void
    {
        $this->runRows($this->site(), 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'clean', self::COMMIT],
        ]);
        $known = $this->site();
        [$run, $ids] = $this->runRows($known, 'react-fancy', [
            ['reference', 'clean', self::COMMIT], ['model', 'failed', null],
        ]);
        DB::table('lab_lanes')->where('id', $ids[1])->update(['test_lane_id' => null,
            'report' => json_encode(['failures' => [['check' => 'acceptance', 'detail' => 'A check outside the known finding failed.']]])]);
        (new KnownRed)->mark($known['id'], 'S11', 'Known finding fixture.');
        $this->refused('react-fancy', $run, 'known-red', 'acceptance');
    }

    private function accepted(string $package, int $run): void
    {
        $result = (new LabCertification)->evaluate($package, '0.1.0', self::COMMIT);
        $this->assertSame([], $result['refusals']);
        $this->assertNotNull($result['certificate']);
        $this->assertSame([$run], array_column($result['certificate']['tests'], 'run_id'));
    }

    private function refused(string $package, int $run, string ...$reasons): void
    {
        $result = (new LabCertification)->evaluate($package, '0.1.0', self::COMMIT);
        $this->assertNull($result['certificate']);
        $text = implode(' ', $result['refusals']);
        $this->assertStringContainsString('run '.$run, $text);
        foreach ($reasons as $reason) {
            $this->assertStringContainsString($reason, $text);
        }
    }

    private function site(bool $page = false, bool $specimen = false): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Cited run settlement', brief: 'b', structural: 's', semantic: 'm', kind: $page ? 'page' : 'site'), 'operator');
        $lanes = [['runtime' => 'php', 'builder' => 'reference', 'reference' => $page ? 'premium-v3' : 'kit-v1']];
        if ($page) {
            $lanes[] = ['runtime' => 'php', 'builder' => 'reference', 'reference' => $specimen ? 'low-contrast-v3' : 'plain-v3'];
        }
        $lanes[] = ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'];
        (new TestLanes)->replace($test['id'], $lanes);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    /** @param list<array{0:string,1:string,2:?string}> $specs */
    private function runRows(array $test, string $package, array $specs, string $state = 'done'): array
    {
        $run = DB::table('lab_runs')->insertGetId([
            'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue', 'digest' => $test['digest'],
            'lane_order' => '[]', 'state' => $state, 'review_policy' => 'checks',
            'started_at' => now(), 'finished_at' => $state === 'done' ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $definitions = DB::table('lab_test_lanes')->where('test_id', $test['id'])->orderBy('position')->get();
        $ids = [];
        foreach ($specs as $index => [$builder, $status, $commit]) {
            $defined = $definitions[$index];
            $this->assertSame($builder, $defined->builder);
            $ids[] = DB::table('lab_lanes')->insertGetId([
                'run_id' => $run, 'test_lane_id' => $defined->id, 'position' => $index + 1,
                'runtime' => $defined->runtime, 'builder' => $builder, 'model' => $defined->model, 'reference' => $defined->reference,
                'status' => $status, 'structural_outcome' => $status === 'clean' ? 'pass' : ($status === 'failed' ? 'fail' : null),
                'semantic_outcome' => $status === 'clean' ? 'pass' : ($status === 'failed' ? 'fail' : null),
                'used' => json_encode($commit === null ? [] : $this->use($package, $commit)), 'stack' => '{}',
                'finished_at' => in_array($status, LabCertification::SETTLED, true) ? now() : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('lab_runs')->where('id', $run)->update(['lane_order' => json_encode($ids)]);

        return [$run, $ids];
    }

    private function use(string $package, string $commit): array
    {
        $composer = in_array($package, ['fancy-cms', 'holy-sheet'], true);

        return [['repo' => $package, 'name' => ($composer ? 'particle-academy/' : '@particle-academy/').$package,
            'ecosystem' => $composer ? 'packagist' : 'npm', 'version' => '0.1.0', 'reference' => $commit]];
    }
}
