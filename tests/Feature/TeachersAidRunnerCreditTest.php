<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\LaravelHost\TeachersAidChecks;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TeachersAidReceiptFixture;
use Tests\TestCase;

final class TeachersAidRunnerCreditTest extends TestCase
{
    use RefreshDatabase;

    public static function captures(): array
    {
        return ['passing' => ['passing'], 'loaded but failed checks' => ['checks'],
            'method returns without a class log' => ['no-class-log'], 'failed provenance' => ['provenance']];
    }

    #[DataProvider('captures')]
    public function test_the_runner_explains_why_credit_is_missing_without_claiming_loaded_code_never_loaded(string $case): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug(TeachersAidChecks::SLUG);
        $tests->approveAsAgent($row['id'], 'test', 'scripted runner credit control');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => TeachersAidChecks::REFERENCE]], reviewPolicy: 'checks');
        $lane = $run['lanes'][0]['id'];
        $root = storage_path('framework/testing/teacher-runner-credit-'.bin2hex(random_bytes(5)));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        $fixture = TeachersAidReceiptFixture::make($root, $lane);
        $host = Mockery::mock(SidecarHost::class);
        $host->shouldReceive('ensure')->once()->andReturn(['dir' => $fixture['summary']['project_dir'], 'key' => 'synthetic-host',
            'starter_commit' => str_repeat('c', 40), 'built_at' => '2026-01-01T00:00:00Z', 'candidate' => []]);
        $runner = new class($host, $fixture, $case) extends LaravelHostRunner
        {
            public function __construct(SidecarHost $host, private array $fixture, private string $case)
            {
                parent::__construct($host);
            }

            public function capture(string $repo, string $hostDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
            {
                $result = $this->fixture['result'];
                if ($this->case !== 'passing') {
                    $result['sqlite']['cases']['bad-refusal'] = 1;
                }
                if ($this->case === 'no-class-log') {
                    File::put($runDir.'/classes.log', '');
                }
                if ($this->case === 'provenance') {
                    $marker = json_decode(File::get($hostDir.'/lab-candidates.json'), true);
                    $marker['teachers-aid']['commit'] = str_repeat('b', 40);
                    TeachersAidReceiptFixture::put($hostDir.'/lab-candidates.json', $marker);
                }
                TeachersAidReceiptFixture::save($runDir, $result);

                return $result;
            }
        };
        $report = $runner->run($lane, LabTest::fromRow($tests->findBySlug(TeachersAidChecks::SLUG)));
        if ($case === 'passing') {
            $this->assertTrue($report->isClean());
            $this->assertSame(str_repeat('a', 40), $report->detail['used_packages'][0]['reference']);

            return;
        }
        $this->assertFalse($report->isClean());
        $this->assertSame([], $report->detail['used_packages']);
        $coverage = array_values(array_filter($report->detail['failures'], static fn (array $failure): bool => $failure['check'] === 'coverage'));
        $this->assertCount(1, $coverage);
        if (in_array($case, ['checks', 'no-class-log'], true)) {
            $this->assertSame('the run loaded teachers-aid, but its checks failed; no coverage credit was recorded', $coverage[0]['detail']);
        } else {
            $this->assertSame('the run could not verify teachers-aid coverage; no coverage credit was recorded', $coverage[0]['detail']);
            $this->assertContains('lockfile', array_column($report->detail['failures'], 'check'));
        }
    }
}
