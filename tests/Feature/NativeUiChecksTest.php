<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\NativeUi\NativeChecks;
use App\Lab\NativeUi\NativeDeviceProof;
use Tests\TestCase;

final class NativeUiChecksTest extends TestCase
{
    public function test_every_declared_consumer_case_must_execute_successfully(): void
    {
        $capture = self::capture();
        $exits = array_fill_keys(['install', 'typecheck', 'android', 'ios', 'jest'], 0);
        $this->assertSame([], NativeChecks::evaluate($capture, $exits, str_repeat('a', 40))['failures']);
        foreach ($capture['jest']['testResults'][0]['assertionResults'] as $index => $case) {
            $broken = $capture;
            $broken['jest']['testResults'][0]['assertionResults'][$index]['status'] = 'failed';
            $this->assertNotEmpty(NativeChecks::evaluate($broken, $exits, str_repeat('a', 40))['failures'], $case['fullName']);
        }
    }

    public function test_missing_duplicate_skipped_and_failed_runs_never_pass(): void
    {
        $exits = array_fill_keys(['install', 'typecheck', 'android', 'ios', 'jest'], 0);
        foreach (['missing', 'duplicate', 'skipped', 'extra', 'suite-failure', 'totals', 'device-unknown', 'device-sha', 'device-ios', 'device-run'] as $fault) {
            $capture = self::capture();
            $cases = &$capture['jest']['testResults'][0]['assertionResults'];
            match ($fault) {
                'missing' => array_pop($cases),
                'duplicate' => $cases[] = $cases[0],
                'extra' => $cases[] = ['fullName' => 'native other Button', 'status' => 'passed'],
                'skipped' => $cases[0]['status'] = 'pending',
                'suite-failure' => $capture['jest']['success'] = false,
                'totals' => $capture['jest']['numPassedTests'] = 17,
                'device-unknown' => $capture['device']['outcome'] = 'unknown',
                'device-sha' => $capture['device']['commit'] = str_repeat('b', 40),
                'device-ios' => $capture['device']['jobs'][1]['conclusion'] = 'failure',
                'device-run' => $capture['device']['run']['status'] = 'in_progress',
            };
            $this->assertNotEmpty(NativeChecks::evaluate($capture, $exits, str_repeat('a', 40))['failures'], $fault);
        }
        foreach (array_keys($exits) as $phase) {
            $broken = $exits;
            $broken[$phase] = 1;
            $this->assertNotEmpty(NativeChecks::evaluate(self::capture(), $broken, str_repeat('a', 40))['failures'], $phase);
            unset($broken[$phase]);
            $this->assertNotEmpty(NativeChecks::evaluate(self::capture(), $broken, str_repeat('a', 40))['failures'], 'missing '.$phase);
        }
    }

    public static function capture(): array
    {
        $sha = str_repeat('a', 40);
        $run = ['id' => 42, 'head_sha' => $sha, 'path' => NativeDeviceProof::WORKFLOW,
            'repository' => ['full_name' => 'Particle-Academy/react-native-fancy'],
            'html_url' => 'https://github.com/Particle-Academy/react-native-fancy/actions/runs/42',
            'status' => 'completed', 'conclusion' => 'success', 'run_attempt' => 1];
        $jobs = array_map(static fn (string $name, int $index): array => ['id' => $index + 1, 'run_id' => 42, 'name' => $name, 'status' => 'completed', 'conclusion' => 'success'], ['android', 'ios'], [0, 1]);
        $cases = [];
        foreach (['light', 'dark'] as $mode) {
            foreach (['Button', 'Input', 'Textarea', 'List', 'Sheet button', 'Sheet backdrop', 'Sheet swipe', 'Theme', 'Accessibility'] as $case) {
                $cases[] = ['fullName' => 'native '.$mode.' '.$case, 'status' => 'passed'];
            }
        }

        return ['device' => NativeDeviceProof::assess(['workflow_runs' => [$run]], ['total_count' => 2, 'jobs' => $jobs], $sha),
            'jest' => ['success' => true, 'numTotalTests' => 18, 'numPassedTests' => 18, 'numFailedTests' => 0, 'numPendingTests' => 0, 'numTodoTests' => 0,
                'numTotalTestSuites' => 1, 'numFailedTestSuites' => 0, 'numPendingTestSuites' => 0,
                'testResults' => [['status' => 'passed', 'assertionResults' => $cases]]]];
    }
}
