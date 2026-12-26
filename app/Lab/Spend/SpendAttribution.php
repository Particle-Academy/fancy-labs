<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use Illuminate\Support\Facades\DB;

/**
 * What a paid call was FOR, read from where it was booked.
 *
 * Every writer already names a ledger session and a subject ("sites-run:758" and
 * "lane-1027", "judging-cal-6" and "point-4"), so the test, run, lane and the
 * approval a call ran under are facts the lab already holds; this reads them
 * once, when the call is booked, instead of asking every writer to pass them and
 * trusting that none forgets. The lane is the authority for its run: an RSI
 * session books lanes of several runs under one proof run's session.
 *
 * Kinds: charlotte (a site page Charlotte built, and the review of it), critic
 * (Charlotte's design critic), document / deck / workbook (a documents lane),
 * judging (a scoring pass), calibration, flow, draft (an agent drafting a test),
 * doc_skills and reviewer_proof (side commands), other.
 */
final class SpendAttribution
{
    public const KINDS = ['charlotte', 'critic', 'document', 'deck', 'workbook', 'judging', 'calibration', 'flow', 'draft', 'doc_skills', 'reviewer_proof', 'advisor', 'other'];

    public const LABS = ['sites', 'documents', 'flow', 'judging', 'tools'];

    /**
     * @return array{provider: ?string, lab: ?string, kind: string, test_id: ?int, run_id: ?int, lane_id: ?int, approval: ?string}
     */
    public static function derive(string $session, ?string $subject, string $purpose, string $model): array
    {
        $out = ['provider' => self::provider($model), 'lab' => null, 'kind' => 'other', 'test_id' => null, 'run_id' => null, 'lane_id' => null, 'approval' => null];

        if ($subject !== null && preg_match('/\Alane-(\d+)(?::advisor:[a-z_]+)?\z/', $subject, $m) === 1) {
            $lane = DB::table('lab_lanes')->where('id', (int) $m[1])->first(['id', 'run_id']);
            if ($lane !== null) {
                $out['lane_id'] = (int) $lane->id;
                $out['run_id'] = (int) $lane->run_id;
            }
        }
        if ($out['run_id'] === null && preg_match('/\A(?:sites|documents)-run:(\d+)\z|\Aflow-lab-run-(\d+)\z/', $session, $m) === 1) {
            $id = (int) ($m[1] !== '' ? $m[1] : $m[2]);
            if (DB::table('lab_runs')->where('id', $id)->exists()) {
                $out['run_id'] = $id;
            }
        }

        $testKind = null;
        if ($out['run_id'] !== null) {
            $run = DB::table('lab_runs')->where('id', $out['run_id'])->first(['test_id', 'lab']);
            if ($run !== null) {
                $out['test_id'] = $run->test_id === null ? null : (int) $run->test_id;
                $out['lab'] = in_array($run->lab, self::LABS, true) ? $run->lab : null;
                $testKind = $out['test_id'] === null ? null : DB::table('lab_tests')->where('id', $out['test_id'])->value('kind');
            }
        }

        if (str_starts_with($session, 'judging-') || $purpose === 'site_judge') {
            $out['lab'] = 'judging';
            $calibration = DB::table('judging_calibrations')->where('ledger_session', $session)->first(['id']);
            if ($calibration !== null) {
                $out['kind'] = 'calibration';
                $out['approval'] = self::calibrationApproval((int) $calibration->id);
            } else {
                $out['kind'] = 'judging';
                $out['approval'] = DB::table('judging_passes')->where('ledger_session', $session)->whereNotNull('approval_question')->orderBy('id')->value('approval_question');
            }

            return $out;
        }

        if ($session === 'doc-skills') {
            return [...$out, 'lab' => 'tools', 'kind' => 'doc_skills'];
        }
        if ($session === 'prove-reviewer') {
            return [...$out, 'lab' => 'tools', 'kind' => 'reviewer_proof'];
        }

        $out['kind'] = match (true) {
            $purpose === 'advisor_turn' => 'advisor',
            $purpose === 'site_critic' => 'critic',
            in_array($purpose, ['site_build', 'site_review', 'site_improve'], true) => 'charlotte',
            in_array($purpose, ['flow_build', 'flow_review'], true) => 'flow',
            $purpose === 'test_draft' => 'draft',
            str_starts_with($purpose, 'doc_') => in_array($testKind, ['document', 'deck', 'workbook'], true) ? $testKind : 'document',
            default => 'other',
        };
        if ($purpose === 'advisor_turn') {
            $approval = trim((string) config('advisor_lab.paid_approval'));
            $out['approval'] = $approval === '' ? null : $approval;
        }
        $out['lab'] ??= match ($out['kind']) {
            'advisor' => 'sites',
            'charlotte', 'critic' => 'sites',
            'flow' => 'flow',
            'document', 'deck', 'workbook' => 'documents',
            default => null,
        };

        return $out;
    }

    public static function provider(string $model): ?string
    {
        return match (true) {
            str_starts_with($model, 'claude-') => 'anthropic',
            str_starts_with($model, 'gpt-'), str_starts_with($model, 'o1'), str_starts_with($model, 'o3') => 'openai',
            str_starts_with($model, 'gemini-') => 'gemini',
            default => null,
        };
    }

    /** A resumed calibration runs under the approval of the one it resumes. */
    private static function calibrationApproval(int $id): ?string
    {
        for ($hops = 0; $hops < 20; $hops++) {
            $row = DB::table('judging_calibrations')->where('id', $id)->first(['approval_question', 'resumes_id']);
            if ($row === null) {
                return null;
            }
            if ($row->approval_question !== null) {
                return (string) $row->approval_question;
            }
            if ($row->resumes_id === null) {
                return null;
            }
            $id = (int) $row->resumes_id;
        }

        return null;
    }
}
