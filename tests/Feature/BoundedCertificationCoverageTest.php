<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BoundedCertificationCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_tests', 'lab_benchmark_tests', 'lab_benchmarks'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_the_coverage_report_is_bounded_for_a_thousand_lane_history(): void
    {
        $test = $this->approved();
        $laneId = DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id');
        // Enough packages to expose per-package history retention. A real report
        // also carries captures/transcripts that planning must never read.
        $report = json_encode(['transcript' => str_repeat('fixture ', 2048), 'failures' => [
            ['code' => 'fixture', 'message' => 'A small historical failure'],
        ], 'checks' => [['code' => 'fixture', 'severity' => 'error']]], JSON_THROW_ON_ERROR);
        for ($batch = 0; $batch < 10; $batch++) {
            $rows = [];
            for ($offset = 0; $offset < 100; $offset++) {
                $number = $batch * 100 + $offset;
                $run = $this->newRun($test);
                $used = [];
                for ($peer = 0; $peer < 5; $peer++) {
                    $package = 'fixture-package-'.(($number + $peer) % 32);
                    $used[] = ['repo' => $package, 'name' => '@fixture/'.$package, 'ecosystem' => 'npm', 'version' => '1.0.0', 'reference' => str_repeat('a', 40)];
                }
                if ($number === 999) {
                    $used[] = ['repo' => 'last-page-package', 'ecosystem' => 'npm'];
                }
                $rows[] = ['run_id' => $run, 'test_lane_id' => $laneId, 'position' => 1, 'builder' => 'reference', 'runtime' => 'php',
                    'status' => 'failed', 'structural_outcome' => 'fail', 'used' => json_encode($used, JSON_THROW_ON_ERROR),
                    'report' => $report, 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('lab_lanes')->insert($rows);
        }

        $historyQueries = $reportQueries = 0;
        DB::listen(static function (QueryExecuted $event) use (&$historyQueries, &$reportQueries): void {
            if (str_starts_with(strtolower($event->sql), 'select') && str_contains($event->sql, 'lab_lanes')) {
                $historyQueries++;
                $reportQueries += (int) str_contains($event->sql, 'report');
            }
        });
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage(false);
        $start = hrtime(true);
        $rows = array_column((new CoverageReport(new LabCertification))->rows([]), null, 'package');
        $seconds = (hrtime(true) - $start) / 1e9;
        $peak = memory_get_peak_usage(false) - $before;

        $message = json_encode(['additional_peak_bytes' => $peak, 'seconds' => $seconds,
            'history_queries' => $historyQueries, 'report_queries' => $reportQueries], JSON_THROW_ON_ERROR);
        $this->assertLessThan(32 * 1024 * 1024, $peak, $message);
        $this->assertLessThan(5.0, $seconds, $message);
        $this->assertLessThanOrEqual(16, $historyQueries, $message);
        $this->assertSame(0, $reportQueries, 'Coverage discovery must not fetch verdict reports. '.$message);
        for ($package = 0; $package < 32; $package++) {
            $this->assertSame(1, $rows['fixture-package-'.$package]['tests_using']);
            $this->assertSame(1, $rows['fixture-package-'.$package]['tests_required']);
        }
        $this->assertSame(1, $rows['last-page-package']['tests_using'], 'Discovery must consume the last keyset page too.');
    }

    public function test_compaction_preserves_the_first_complete_ecosystem_in_run_order(): void
    {
        $test = $this->approved();
        $first = $this->newRun($test);
        $second = $this->newRun($test);
        foreach ([[$first, 1, null], [$second, 1, 'npm'], [$first, 2, 'packagist']] as [$run, $position, $ecosystem]) {
            DB::table('lab_lanes')->insert(['run_id' => $run, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'),
                'position' => $position, 'builder' => 'reference', 'runtime' => 'php', 'status' => 'clean',
                'used' => json_encode([['repo' => 'multi-runtime-package', 'ecosystem' => $ecosystem]]), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame('packagist', (new LabCertification)->plan('multi-runtime-package')['ecosystem']);
    }

    public function test_discovery_ignores_unlinked_unsettled_and_wrong_digest_lanes(): void
    {
        $test = $this->approved();
        $lane = DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id');
        foreach (['unlinked', 'running', 'wrong-digest'] as $kind) {
            $run = $this->newRun($test);
            if ($kind === 'wrong-digest') {
                DB::table('lab_runs')->where('id', $run)->update(['digest' => str_repeat('f', 64)]);
            }
            DB::table('lab_lanes')->insert(['run_id' => $run, 'test_lane_id' => $kind === 'unlinked' ? null : $lane,
                'position' => 1, 'builder' => 'reference', 'runtime' => 'php', 'status' => $kind === 'running' ? 'running' : 'clean',
                'used' => json_encode([['repo' => $kind, 'ecosystem' => 'npm']]), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame([], (new LabCertification)->observedPackages());
    }

    public function test_the_index_is_local_to_the_reader_and_does_not_hide_new_evidence(): void
    {
        $test = $this->approved();
        $this->assertSame([], (new LabCertification)->plan('new-package')['tests']);
        DB::table('lab_lanes')->insert(['run_id' => $this->newRun($test), 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'),
            'position' => 1, 'builder' => 'reference', 'runtime' => 'php', 'status' => 'clean',
            'used' => json_encode([['repo' => 'new-package', 'ecosystem' => 'npm']]), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertCount(1, (new LabCertification)->plan('new-package')['tests']);
    }

    public function test_an_excluded_model_only_test_cannot_break_an_unrelated_counted_lineage(): void
    {
        $counted = $this->approved();
        $excluded = $this->approved();
        DB::table('lab_test_lanes')->where('test_id', $excluded['id'])->update(['builder' => 'model', 'reference' => null, 'model' => 'claude-sonnet-5-5']);
        DB::table('lab_tests')->where('id', $excluded['id'])->update(['supersedes_id' => $excluded['id']]);
        $this->assertSame([$counted['id']], array_column(array_column((new LabCertification)->plan('fancy-cms')['tests'], 'test'), 'id'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cyclic');
        (new LabCertification)->plan('react-fancy');
    }

    private function approved(): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Bounded coverage fixture', brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'test');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    private function newRun(array $test): int
    {
        return DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'],
            'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks', 'created_at' => now(), 'updated_at' => now()]);
    }
}
