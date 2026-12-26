<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteGuideVersion;
use Illuminate\Support\Facades\DB;

/**
 * A lane, and the test it ran, as a report the fancy agent can work from.
 *
 * This is what the one-click "Report to fancy" button files. Nobody types
 * anything, so everything the agent needs has to come from the record itself:
 * what the test asked for, what the lane built and with which packages, both
 * verdicts with their reasoning and evidence, what was observed, any error, and
 * the steps it took.
 *
 * Everything here is plain text for a fenced block. A verdict's reasoning is a
 * model's output and a brief is an operator's words; neither is markdown this
 * issue should render.
 */
final class LaneResults
{
    /** Tool traffic is counted, not listed: it is in the run room, and it would bury the steps. */
    private const QUIET_STEPS = ['tool_call', 'tool_result', 'thought', 'lane.0l'];

    /** Room for everything, under GitHub's 65,536-character issue body. */
    private const MAX_RESULTS = 50000;

    public static function report(int $laneId): ?LabError
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        if ($lane === null) {
            return null;
        }

        $run = DB::table('lab_runs')->find($lane->run_id);
        $test = $run === null ? null : DB::table('lab_tests')->find($run->test_id);
        $lab = (string) ($run->lab ?? 'documents');
        $shaped = LabRuns::shapeLane($lane, $lab);
        $report = is_array($shaped['report']) ? $shaped['report'] : [];

        $testName = $test === null ? '' : ' "'.$test->title.'"';

        return new LabError(
            source: LabError::SOURCE_MANUAL,
            summary: 'Lane #'.$laneId.$testName.' ('.$shaped['label'].')',
            exceptionClass: null,
            message: self::headline($shaped),
            context: array_filter([
                'lane_id' => (int) $lane->id,
                'run_id' => (int) $lane->run_id,
                'url' => url('/runs/'.$lane->run_id.'?lane='.$lane->id),
                'lane' => $shaped['label'],
                'test_id' => $test === null ? null : (int) $test->id,
                'test' => $test->title ?? null,
                'test_slug' => $test->slug ?? null,
                'test_revision' => $test === null ? null : (int) $test->revision,
                'lab' => $run->lab ?? null,
                'runtime' => $shaped['runtime'],
                'builder' => $shaped['builder'],
                'model' => $shaped['model'],
                'reference' => $shaped['reference'],
                'status' => $shaped['status'],
                'started_at' => $shaped['started_at'],
                'finished_at' => $shaped['finished_at'],
                'stack' => $shaped['stack'],
            ], static fn (mixed $v): bool => $v !== null && $v !== ''),
            results: self::results($shaped, $report, $test),
        );
    }

    /**
     * One line: how the lane ended. It is the issue title's tail, so it says the
     * outcome in the words the run room uses.
     *
     * @param  array<string,mixed>  $lane
     */
    private static function headline(array $lane): string
    {
        $line = $lane['status'].' -- structural '.self::outcome($lane['structural'], $lane['status'])
            .', semantic '.self::outcome($lane['semantic'], $lane['status']);

        $error = trim((string) strtok((string) $lane['error'], "\n"));

        return $error === '' ? $line : $line.' -- '.mb_substr($error, 0, 160);
    }

    /** The run room's vocabulary: an unreachable verdict is "unjudged", a missing one "not run". */
    private static function outcome(?string $outcome, string $status): string
    {
        return match (true) {
            $outcome === 'unknown' => 'unjudged',
            $outcome !== null => $outcome,
            in_array($status, ['queued', 'running'], true) => 'pending',
            default => 'not run',
        };
    }

    /**
     * @param  array<string,mixed>  $lane
     * @param  array<string,mixed>  $report
     */
    private static function results(array $lane, array $report, ?object $test): string
    {
        $out = [];

        $out[] = self::headline($lane);
        $out[] = '';

        if ($test !== null) {
            $out[] = '== The test: '.$test->title.' ('.$test->slug.', revision '.$test->revision.', '.$test->lab.' lab)';
            $out[] = '';
            $out[] = 'Brief:';
            $out[] = self::indent((string) $test->brief);
            self::section($out, 'Structural expectation', (string) $test->structural);
            self::section($out, 'Semantic expectation', (string) $test->semantic);

            $kinds = json_decode((string) $test->must_use_kinds, true);
            if (is_array($kinds) && $kinds !== []) {
                $out[] = 'Must use kinds: '.implode(', ', $kinds);
            }
            if ((bool) $test->expects_pause) {
                $out[] = 'Expects the run to pause for input.';
            }
            self::section($out, 'Input', (string) ($test->input ?? ''));
            $out[] = '';
        }

        $out[] = '== The lane: '.$lane['label'];
        $out[] = 'Status: '.$lane['status'].'   Started: '.($lane['started_at'] ?? '-').'   Finished: '.($lane['finished_at'] ?? '-');
        foreach (self::stackLines($lane['stack']) as $line) {
            $out[] = $line;
        }
        foreach (['mode' => 'Mode', 'gap' => 'Gap', 'artifact' => 'Artifact', 'artifact_run' => 'Artifact run', 'read_as_plain' => 'Read as plain'] as $key => $label) {
            if (array_key_exists($key, $report) && $report[$key] !== null) {
                $out[] = $label.': '.(is_bool($report[$key]) ? ($report[$key] ? 'yes' : 'no') : (is_scalar($report[$key]) ? (string) $report[$key] : json_encode($report[$key])));
            }
        }
        if (is_array($report['kinds_used'] ?? null) && $report['kinds_used'] !== []) {
            $out[] = 'Kinds used: '.implode(', ', $report['kinds_used']);
        }
        self::section($out, 'Lane error', (string) $lane['error']);
        self::section($out, 'Read-back error', (string) ($report['read_back_error'] ?? ''));
        $out[] = '';

        foreach (['structural' => 'Structural', 'semantic' => 'Semantic'] as $key => $label) {
            $verdict = is_array($report[$key] ?? null) ? $report[$key] : null;
            $out[] = '== '.$label.' verdict: '.self::outcome($lane[$key], (string) $lane['status']);
            $reasoning = (string) ($verdict['reasoning'] ?? $lane[$key.'_reasoning'] ?? '');
            if (trim($reasoning) !== '') {
                $out[] = self::indent($reasoning);
            }
            $evidence = is_array($verdict['evidence'] ?? null) ? $verdict['evidence'] : [];
            if ($evidence !== []) {
                $out[] = 'Evidence:';
                foreach ($evidence as $item) {
                    $out[] = '  - '.(is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            }
            $out[] = '';
        }

        if (is_array($report['observations'] ?? null) && $report['observations'] !== []) {
            $out[] = '== Observations';
            foreach ($report['observations'] as $item) {
                $out[] = '  - '.(is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            $out[] = '';
        }

        $out[] = '== Steps';
        foreach (self::steps((int) $lane['id']) as $line) {
            $out[] = $line;
        }
        $out[] = '';

        if (($report['read_back'] ?? null) !== null) {
            $out[] = '== What was read back';
            $out[] = self::indent(mb_substr(is_string($report['read_back']) ? $report['read_back'] : (string) json_encode($report['read_back'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 8000));
            $out[] = '';
        }

        if (($report['exported'] ?? null) !== null) {
            $out[] = '== The workflow it built (exported)';
            $out[] = mb_substr((string) json_encode($report['exported'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 16000);
            $out[] = '';
        }

        $text = rtrim(implode("\n", $out));

        return mb_strlen($text) > self::MAX_RESULTS
            ? mb_substr($text, 0, self::MAX_RESULTS)."\n\n[cut at ".self::MAX_RESULTS.' characters; the rest is in the run room]'
            : $text;
    }

    /**
     * The packages that did the work, with the versions that ran.
     *
     * @param  array<string,mixed>|null  $stack
     * @return list<string>
     */
    private static function stackLines(?array $stack): array
    {
        if ($stack === null) {
            return [];
        }

        $parts = [];
        foreach ($stack as $role => $value) {
            if (is_array($value) && isset($value['name'])) {
                $parts[] = $role.' '.$value['name'].(($value['version'] ?? null) ? ' '.$value['version'] : '');
            }
        }

        $candidate = SiteGuideVersion::describe($stack);

        return [...($parts === [] ? [] : ['Stack: '.implode(', ', $parts)]), ...($candidate === null ? [] : [$candidate])];
    }

    /** @return list<string> */
    private static function steps(int $laneId): array
    {
        $lines = [];
        $quiet = 0;

        foreach (DB::table('lab_lane_activities')->where('lane_id', $laneId)->orderBy('id')->get(['kind', 'summary', 'level', 'created_at']) as $step) {
            if (in_array($step->kind, self::QUIET_STEPS, true)) {
                $quiet += (int) ($step->kind !== 'lane.0l');

                continue;
            }
            $at = $step->created_at === null ? '--:--:--' : substr((string) $step->created_at, 11, 8);
            $mark = $step->level === 'bad' ? '!' : ($step->level === 'good' ? '+' : ' ');
            $lines[] = '  '.$at.' '.$mark.' '.$step->kind.': '.$step->summary;
        }

        if ($quiet > 0) {
            $lines[] = '  ('.$quiet.' tool calls, tool results and thoughts are in the run room)';
        }

        return $lines === [] ? ['  (no steps recorded)'] : $lines;
    }

    /** @param list<string> $out */
    private static function section(array &$out, string $label, string $text): void
    {
        if (trim($text) === '') {
            return;
        }
        $out[] = $label.':';
        $out[] = self::indent($text);
    }

    private static function indent(string $text): string
    {
        return implode("\n", array_map(static fn (string $l): string => rtrim('  '.$l), explode("\n", rtrim($text))));
    }
}
