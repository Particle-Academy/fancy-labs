<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\TeachersAidUsage;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\TeachersAidReceiptFixture;
use Tests\TestCase;

final class TeachersAidUsageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/teacher-originals-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/runs/lane-1');
        config(['lab.kit_site.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->root);
        } finally {
            parent::tearDown();
        }
    }

    public function test_sealing_cannot_overwrite_the_original_exit_receipt(): void
    {
        $directory = $this->root.'/runs/lane-1';
        File::put($directory.'/teachers-job.json', '{}');
        File::put($directory.'/laravel-host-result.json', '{}');
        TeachersAidUsage::seal($directory, ['live' => 0, 'inproc' => 0]);
        $original = File::get($directory.'/teachers-exit.json');
        try {
            TeachersAidUsage::seal($directory, ['live' => 1, 'inproc' => 1]);
            $this->fail('The original exit receipt was overwritten.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('overwrite', $error->getMessage());
        }
        $this->assertSame($original, File::get($directory.'/teachers-exit.json'));
    }

    public static function originalDefects(): array
    {
        return ['different lane' => ['lane'], 'failed live driver' => ['live'], 'failed probe driver' => ['inproc'],
            'result edited' => ['result'], 'job edited' => ['job'], 'bound changed' => ['bound'], 'foreign host' => ['host']];
    }

    #[DataProvider('originalDefects')]
    public function test_foreign_partial_or_changed_originals_are_refused_before_candidate_credit(string $defect): void
    {
        $directory = $this->root.'/runs/lane-1';
        $host = $this->root.'/host';
        $job = ['schema' => 'flabs.teachers-job.v1', 'lane_id' => 1, 'host' => $host, 'trace_records' => 512];
        File::put($directory.'/teachers-job.json', json_encode($job));
        $result = ['job_sha256' => hash_file('sha256', $directory.'/teachers-job.json'), 'driver_exits' => ['live' => 0, 'inproc' => 0]];
        File::put($directory.'/laravel-host-result.json', json_encode($result));
        $exits = $result['driver_exits'];
        if (in_array($defect, ['live', 'inproc'], true)) {
            $exits[$defect] = 1;
        }
        TeachersAidUsage::seal($directory, $exits);
        if ($defect === 'result') {
            File::append($directory.'/laravel-host-result.json', ' ');
        } elseif ($defect === 'job') {
            File::append($directory.'/teachers-job.json', ' ');
        } elseif ($defect === 'bound') {
            config(['lab.laravel_host.teachers_trace_records' => 2]);
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($defect === 'lane' ? 'original Teachers-aid lane receipts' : 'changed, partial or foreign');
        TeachersAidUsage::collect(['run_dir' => $directory, 'lane_id' => $defect === 'lane' ? 2 : 1, 'project_dir' => $defect === 'host' ? $this->root : $host]);
    }

    public function test_an_observer_must_match_the_committed_consumer_bytes(): void
    {
        $host = $this->root.'/host';
        File::copyDirectory(base_path('lanes/laravel-host/teachers-aid/host'), $host);
        $sources = TeachersAidUsage::sources();
        TeachersAidUsage::verifySource($host, $sources);
        File::append($host.'/app/Support/ObservedTeacher.php', ' changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('consumer or observer bytes');
        TeachersAidUsage::verifySource($host, $sources);
    }

    public function test_a_partial_source_inventory_cannot_pass(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('inventory');
        TeachersAidUsage::verifySource($this->root, []);
    }

    public function test_a_fully_verified_passing_run_earns_only_its_selected_commit(): void
    {
        $fixture = TeachersAidReceiptFixture::make($this->root);
        $this->assertSame([['repo' => 'teachers-aid', 'name' => 'particle-academy/teachers-aid', 'ecosystem' => 'packagist',
            'version' => '0.3.0', 'reference' => str_repeat('a', 40)]], TeachersAidUsage::collect($fixture['summary']));
    }

    public function test_valid_execution_with_failed_checks_earns_no_credit(): void
    {
        $fixture = TeachersAidReceiptFixture::make($this->root);
        $this->assertCount(1, TeachersAidUsage::collect($fixture['summary']));
        // Only the independent SQL check changes; method returns and all provenance remain valid.
        $fixture['result']['sqlite']['cases']['bad-refusal'] = 1;
        TeachersAidReceiptFixture::save($fixture['summary']['run_dir'], $fixture['result']);
        $this->assertSame([], TeachersAidUsage::collect($fixture['summary']));
    }

    public function test_collect_reverifies_the_host_even_when_the_executed_bytes_still_match(): void
    {
        $fixture = TeachersAidReceiptFixture::make($this->root);
        $this->assertCount(1, TeachersAidUsage::collect($fixture['summary']));
        $marker = json_decode(File::get($fixture['summary']['project_dir'].'/lab-candidates.json'), true);
        $marker['teachers-aid']['commit'] = str_repeat('b', 40);
        TeachersAidReceiptFixture::put($fixture['summary']['project_dir'].'/lab-candidates.json', $marker);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('host marker');
        TeachersAidUsage::collect($fixture['summary']);
    }

    public function test_a_plausible_execution_summary_must_equal_the_original_method_returns(): void
    {
        $fixture = TeachersAidReceiptFixture::make($this->root);
        $this->assertCount(1, TeachersAidUsage::collect($fixture['summary']));
        $fixture['result']['execution']['per_kind']['respond']++;
        $fixture['result']['execution']['records']++;
        TeachersAidReceiptFixture::save($fixture['summary']['run_dir'], $fixture['result']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('execution summary differs');
        TeachersAidUsage::collect($fixture['summary']);
    }

    public function test_equal_nonzero_driver_exits_are_refused_before_checks_or_credit(): void
    {
        $fixture = TeachersAidReceiptFixture::make($this->root);
        $this->assertCount(1, TeachersAidUsage::collect($fixture['summary']));
        $fixture['result']['driver_exits']['live'] = 1;
        TeachersAidReceiptFixture::save($fixture['summary']['run_dir'], $fixture['result']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed, partial or foreign');
        TeachersAidUsage::collect($fixture['summary']);
    }
}
