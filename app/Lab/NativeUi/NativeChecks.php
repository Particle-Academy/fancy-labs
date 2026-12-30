<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

use App\Lab\LaravelHost\StepBook;

/** Original Jest results and exact-commit device evidence; no caller pass flag. */
final class NativeChecks
{
    public const CASES = ['Button', 'Input', 'Textarea', 'List', 'Sheet button', 'Sheet backdrop', 'Sheet swipe', 'Theme', 'Accessibility'];

    public const PHASES = ['install', 'typecheck', 'android', 'ios', 'jest'];

    public static function evaluate(array $capture, array $exits, string $commit): array
    {
        $book = new StepBook([...self::PHASES, 'device-evidence'], []);
        foreach (self::PHASES as $phase) {
            $book->look($phase);
            $book->is($phase, 'exit', $exits[$phase] ?? null, 0, 'the original command must finish successfully');
        }
        $jest = $capture['jest'] ?? [];
        $expected = [];
        foreach (['light', 'dark'] as $mode) {
            foreach (self::CASES as $case) {
                $expected[] = 'native '.$mode.' '.$case;
            }
        }
        $actual = [];
        foreach ($jest['testResults'] ?? [] as $suite) {
            $book->is('jest', 'suite status', $suite['status'] ?? null, 'passed', 'the native consumer suite actually passed');
            foreach ($suite['assertionResults'] ?? [] as $case) {
                $actual[] = $case['fullName'] ?? null;
                $book->is('jest', (string) ($case['fullName'] ?? 'unnamed'), $case['status'] ?? null, 'passed', 'every declared consumer behaviour must run');
            }
        }
        sort($actual);
        sort($expected);
        $book->is('jest', 'case inventory', $actual, $expected, 'no missing, duplicate, extra or skipped cases');
        foreach (['success' => true, 'numTotalTests' => 18, 'numPassedTests' => 18, 'numFailedTests' => 0, 'numPendingTests' => 0, 'numTodoTests' => 0,
            'numTotalTestSuites' => 1, 'numFailedTestSuites' => 0, 'numPendingTestSuites' => 0] as $key => $value) {
            $book->is('jest', $key, $jest[$key] ?? null, $value, 'Jest totals must agree with the complete inventory');
        }
        $book->look('device-evidence');
        $proof = $capture['device'] ?? [];
        $run = $proof['run'] ?? [];
        $checked = NativeDeviceProof::assess(['workflow_runs' => [[
            'id' => $run['id'] ?? null, 'head_sha' => $run['commit'] ?? null, 'path' => $run['workflow'] ?? null,
            'repository' => ['full_name' => $proof['repository'] ?? null], 'html_url' => $run['url'] ?? null,
            'status' => $run['status'] ?? null, 'conclusion' => $run['conclusion'] ?? null,
            'run_attempt' => $run['attempt'] ?? null,
        ]]], ['total_count' => count($proof['jobs'] ?? []), 'jobs' => $proof['jobs'] ?? []], $commit);
        if (($proof['commit'] ?? null) !== $commit || ($proof['outcome'] ?? null) !== 'pass' || $checked['outcome'] !== 'pass') {
            $book->problem('device-evidence', ($proof['outcome'] ?? null) === 'unknown' ? 'GitHub device evidence is unknown.' : $checked['reason']);
        }

        return $book->result([]);
    }
}
