<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\NativeUi\NativeDeviceProof;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class NativeDeviceProofTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_only_both_successful_device_jobs_on_the_selected_commit_pass(): void
    {
        [$runs, $jobs] = self::evidence();
        $proof = NativeDeviceProof::assess($runs, $jobs, self::SHA);
        $this->assertSame('pass', $proof['outcome']);
        $this->assertSame(self::SHA, $proof['commit']);
        $this->assertSame(42, $proof['run']['id']);
        $this->assertSame('https://github.com/Particle-Academy/react-native-fancy/actions/runs/42', $proof['run']['url']);
        $this->assertSame(['android', 'ios'], array_column($proof['jobs'], 'name'));
    }

    public static function badEvidence(): array
    {
        return ['no run' => ['missing'], 'another commit' => ['commit'], 'another workflow' => ['workflow'],
            'unfinished run' => ['running'], 'failed run' => ['failed'], 'cancelled run' => ['cancelled'],
            'missing ios' => ['missing-job'], 'ios failed' => ['failed-job'], 'android cancelled' => ['cancelled-job'],
            'ios unfinished' => ['running-job'], 'foreign job' => ['foreign-job'], 'duplicate required job' => ['duplicate'],
            'another repository' => ['repository'], 'untrusted address' => ['address'], 'oversized inventory' => ['oversized']];
    }

    public function test_a_job_without_a_runner_is_not_reported_as_a_failed_component_test(): void
    {
        [$runs, $jobs] = self::evidence();
        $runs['workflow_runs'][0]['conclusion'] = 'failure';
        $runs['workflow_runs'][0]['run_attempt'] = 2;
        $jobs['jobs'][1] += ['steps' => [], 'runner_id' => 0];
        $jobs['jobs'][1]['conclusion'] = 'failure';
        $proof = NativeDeviceProof::assess($runs, $jobs, self::SHA);
        $this->assertSame('fail', $proof['outcome']);
        $this->assertSame('not_proven', $proof['classification']);
        $this->assertStringContainsString('runner', $proof['reason']);
        $this->assertSame(2, $proof['run']['attempt']);
    }

    public function test_a_truncated_job_inventory_is_not_proven(): void
    {
        [$runs, $jobs] = self::evidence();
        $jobs['total_count'] = 3;
        $this->assertSame('fail', NativeDeviceProof::assess($runs, $jobs, self::SHA)['outcome']);
    }

    #[DataProvider('badEvidence')]
    public function test_missing_wrong_or_unsuccessful_device_evidence_fails(string $fault): void
    {
        [$runs, $jobs] = self::evidence();
        $run = &$runs['workflow_runs'][0];
        if ($fault === 'missing') {
            $runs['workflow_runs'] = [];
        } elseif ($fault === 'commit') {
            $run['head_sha'] = str_repeat('b', 40);
        } elseif ($fault === 'workflow') {
            $run['path'] = '.github/workflows/ci.yml';
        } elseif ($fault === 'running') {
            $run['status'] = 'in_progress';
            $run['conclusion'] = null;
        } elseif (in_array($fault, ['failed', 'cancelled'], true)) {
            $run['conclusion'] = $fault === 'failed' ? 'failure' : 'cancelled';
        } elseif ($fault === 'missing-job') {
            array_pop($jobs['jobs']);
            $jobs['total_count'] = 1;
        } elseif ($fault === 'failed-job') {
            $jobs['jobs'][1]['conclusion'] = 'failure';
        } elseif ($fault === 'cancelled-job') {
            $jobs['jobs'][0]['conclusion'] = 'cancelled';
        } elseif ($fault === 'running-job') {
            $jobs['jobs'][1]['status'] = 'in_progress';
        } elseif ($fault === 'foreign-job') {
            $jobs['jobs'][0]['run_id'] = 41;
        } elseif ($fault === 'duplicate') {
            $jobs['jobs'][] = $jobs['jobs'][0];
            $jobs['total_count'] = 3;
        } elseif ($fault === 'repository') {
            $run['repository']['full_name'] = 'example/example';
        } elseif ($fault === 'address') {
            $run['html_url'] = 'https://example.test/run/42';
        } elseif ($fault === 'oversized') {
            $jobs['total_count'] = 101;
        }
        unset($run);
        $this->assertSame('fail', NativeDeviceProof::assess($runs, $jobs, self::SHA)['outcome']);
    }

    public function test_an_older_green_run_never_hides_the_latest_failed_exact_commit_run(): void
    {
        [$runs, $jobs] = self::evidence();
        $latest = $runs['workflow_runs'][0];
        $latest['id'] = 43;
        $latest['html_url'] = 'https://github.com/Particle-Academy/react-native-fancy/actions/runs/43';
        $latest['conclusion'] = 'failure';
        $runs['workflow_runs'][] = $latest;
        $this->assertSame('fail', NativeDeviceProof::assess($runs, $jobs, self::SHA)['outcome']);
    }

    public static function evidence(): array
    {
        return [['workflow_runs' => [['id' => 42, 'head_sha' => self::SHA, 'name' => 'Device tests', 'path' => '.github/workflows/device.yml',
            'status' => 'completed', 'conclusion' => 'success', 'run_attempt' => 1,
            'html_url' => 'https://github.com/Particle-Academy/react-native-fancy/actions/runs/42',
            'repository' => ['full_name' => 'Particle-Academy/react-native-fancy']]]],
            ['total_count' => 2, 'jobs' => [
                ['id' => 1, 'run_id' => 42, 'name' => 'android', 'status' => 'completed', 'conclusion' => 'success'],
                ['id' => 2, 'run_id' => 42, 'name' => 'ios', 'status' => 'completed', 'conclusion' => 'success'],
            ]]];
    }
}
