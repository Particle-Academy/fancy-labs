<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records an error locally, or files a "[0L]" issue at an explicit destination
 * and notifies an explicitly configured reviewer.
 *
 * ## One issue per error, not per occurrence
 *
 * Errors are keyed by {@see Fingerprint}. The first occurrence files an issue
 * and sends a DM. A repeat while the issue is OPEN adds a comment -- at most
 * once per `repeat_comment_minutes`, carrying how many occurrences it covers --
 * and sends nothing: the agent was already told, and a lab failing in a loop
 * must not bury the inbox. A repeat after the issue was CLOSED is a regression:
 * a new issue that links the old one, and a DM that says so.
 *
 * ## The DM is sent even when GitHub is not reachable
 *
 * If filing fails, the row is recorded `unfiled` with the reason and the DM
 * carries the whole error instead of a link. The next occurrence tries to file
 * again. Nothing here throws: reporting an error must never become a second
 * error in the middle of a lane.
 */
final class ZeroLearningReporter
{
    public const TITLE_PREFIX = '[0L] ';

    public function __construct(
        private readonly IssueTracker $issues,
        private readonly AgentInbox $inbox,
    ) {}

    /**
     * @return array{outcome:string, issue_number:?int, issue_url:?string, notified:?array{ok:bool,message:string}, error:?string}
     */
    public function report(LabError $error): array
    {
        try {
            return $this->reportOrThrow($error);
        } catch (Throwable $e) {
            return ['outcome' => 'failed', 'issue_number' => null, 'issue_url' => null, 'notified' => null, 'error' => $e::class.': '.$e->getMessage()];
        }
    }

    public static function title(LabError $error): string
    {
        $first = trim((string) strtok(Fingerprint::normaliseForTitle($error->message), "\n"));
        $title = self::TITLE_PREFIX.$error->summary.($first !== '' ? ': '.$first : '');

        return mb_strlen($title) > 200 ? rtrim(mb_substr($title, 0, 199)).'…' : $title;
    }

    /** @return array{outcome:string, issue_number:?int, issue_url:?string, notified:?array{ok:bool,message:string}, error:?string} */
    private function reportOrThrow(LabError $error): array
    {
        if (trim((string) config('flabs.issue_repo', '')) === '') {
            return $this->recordLocally($error);
        }
        $fingerprint = Fingerprint::of($error);
        $now = Carbon::now();
        $row = DB::table('zero_learning_reports')->where('fingerprint', $fingerprint)->first();

        if ($row === null) {
            return $this->fileNew($error, $fingerprint, $now, regressionOf: null);
        }

        // A lane reported again while its issue is open: the results are the same
        // record, so point at the issue and add nothing -- no count, no comment.
        if ($error->source === LabError::SOURCE_MANUAL && $row->issue_number !== null && $this->issues->isOpen((int) $row->issue_number) !== false) {
            return ['outcome' => 'already', 'issue_number' => (int) $row->issue_number, 'issue_url' => $row->issue_url, 'notified' => null, 'error' => null];
        }

        DB::table('zero_learning_reports')->where('id', $row->id)->update([
            'occurrences' => $row->occurrences + 1,
            'uncommented' => $row->uncommented + 1,
            'last_seen_at' => $now,
            'last_context' => json_encode($error->context),
            'updated_at' => $now,
        ]);
        $row = DB::table('zero_learning_reports')->find($row->id);

        if ($row->issue_number === null) {
            // Filing failed before. Try again, and tell the agent only if it now lands.
            return $this->retryFiling($error, $row, $now);
        }

        if ($this->issues->isOpen((int) $row->issue_number) === false) {
            return $this->fileNew($error, $fingerprint, $now, regressionOf: $row);
        }

        $window = max(0, (int) config('flabs.repeat_comment_minutes', 10));
        $due = $row->last_commented_at === null || Carbon::parse($row->last_commented_at)->addMinutes($window)->lte($now);

        if (! $due) {
            return ['outcome' => 'counted', 'issue_number' => (int) $row->issue_number, 'issue_url' => $row->issue_url, 'notified' => null, 'error' => null];
        }

        $this->issues->comment((int) $row->issue_number, $this->repeatBody($error, $row));
        DB::table('zero_learning_reports')->where('id', $row->id)->update([
            'uncommented' => 0,
            'last_commented_at' => $now,
            'updated_at' => $now,
        ]);

        return ['outcome' => 'commented', 'issue_number' => (int) $row->issue_number, 'issue_url' => $row->issue_url, 'notified' => null, 'error' => null];
    }

    /** @return array{outcome:string, issue_number:?int, issue_url:?string, notified:?array{ok:bool,message:string}, error:?string} */
    private function fileNew(LabError $error, string $fingerprint, Carbon $now, ?object $regressionOf): array
    {
        $title = self::title($error);
        $body = $this->issueBody($error, $fingerprint, $regressionOf);

        $issue = null;
        $filingError = null;
        try {
            $issue = $this->issues->create($title, $body);
        } catch (Throwable $e) {
            $filingError = $e->getMessage();
        }

        $values = [
            'source' => $error->source,
            'title' => $title,
            'issue_number' => $issue['number'] ?? null,
            'issue_url' => $issue['url'] ?? null,
            'state' => $issue === null ? 'unfiled' : 'filed',
            'filing_error' => $filingError,
            'uncommented' => 0,
            'last_context' => json_encode($error->context),
            'last_seen_at' => $now,
            // The issue itself is the first note, so the comment window starts now:
            // a repeat a minute later is counted, not commented.
            'last_commented_at' => $issue === null ? null : $now,
            'updated_at' => $now,
        ];

        if ($regressionOf === null) {
            DB::table('zero_learning_reports')->insert($values + [
                'fingerprint' => $fingerprint,
                'occurrences' => 1,
                'first_seen_at' => $now,
                'created_at' => $now,
            ]);
        } else {
            DB::table('zero_learning_reports')->where('id', $regressionOf->id)->update($values);
        }

        $notified = $this->notify(
            $this->dmText($error, $title, $issue, $filingError, $regressionOf),
        );

        DB::table('zero_learning_reports')->where('fingerprint', $fingerprint)->update([
            'notify_result' => ($notified['ok'] ? 'delivered: ' : 'NOT delivered: ').$notified['message'],
        ]);

        return [
            'outcome' => $issue === null ? 'unfiled' : ($regressionOf === null ? 'filed' : 'regressed'),
            'issue_number' => $issue['number'] ?? null,
            'issue_url' => $issue['url'] ?? null,
            'notified' => $notified,
            'error' => $filingError,
        ];
    }

    /** @return array{outcome:string, issue_number:?int, issue_url:?string, notified:?array{ok:bool,message:string}, error:?string} */
    private function retryFiling(LabError $error, object $row, Carbon $now): array
    {
        try {
            $issue = $this->issues->create($row->title, $this->issueBody($error, $row->fingerprint, null, occurrences: (int) $row->occurrences));
        } catch (Throwable $e) {
            DB::table('zero_learning_reports')->where('id', $row->id)->update(['filing_error' => $e->getMessage(), 'updated_at' => $now]);

            return ['outcome' => 'unfiled', 'issue_number' => null, 'issue_url' => null, 'notified' => null, 'error' => $e->getMessage()];
        }

        DB::table('zero_learning_reports')->where('id', $row->id)->update([
            'issue_number' => $issue['number'],
            'issue_url' => $issue['url'],
            'state' => 'filed',
            'filing_error' => null,
            'uncommented' => 0,
            'last_commented_at' => $now,
            'updated_at' => $now,
        ]);

        $notified = $this->notify(
            $this->dmText($error, $row->title, $issue, null, null, previouslyUnfiled: (int) $row->occurrences),
        );

        return ['outcome' => 'filed', 'issue_number' => $issue['number'], 'issue_url' => $issue['url'], 'notified' => $notified, 'error' => null];
    }

    private function recordLocally(LabError $error): array
    {
        $fingerprint = Fingerprint::of($error);
        $now = Carbon::now();
        $row = DB::table('zero_learning_reports')->where('fingerprint', $fingerprint)->first();
        $values = [
            'last_context' => json_encode(['context' => $error->context, 'error' => $error], JSON_THROW_ON_ERROR),
            'filing_error' => GhIssueTracker::NOT_CONFIGURED,
            'last_seen_at' => $now,
            'updated_at' => $now,
        ];
        if ($row === null) {
            DB::table('zero_learning_reports')->insert($values + [
                'fingerprint' => $fingerprint, 'source' => $error->source,
                'title' => self::title($error), 'state' => 'unfiled',
                'occurrences' => 1, 'uncommented' => 0, 'first_seen_at' => $now, 'created_at' => $now,
            ]);
        } else {
            // Keep any historical issue identity; disabling a destination never
            // rewrites an issue that was already filed or asks for its status.
            DB::table('zero_learning_reports')->where('id', $row->id)->update($values + [
                'occurrences' => $row->occurrences + 1, 'uncommented' => $row->uncommented + 1,
            ]);
        }

        return ['outcome' => 'unconfigured', 'issue_number' => null, 'issue_url' => null,
            'notified' => null, 'error' => GhIssueTracker::NOT_CONFIGURED];
    }

    private function notify(string $text): array
    {
        $to = trim((string) config('flabs.feedback_agent', ''));

        return $to === ''
            ? ['ok' => false, 'message' => 'No feedback agent is configured.']
            : $this->inbox->send($to, $text);
    }

    private function issueBody(LabError $error, string $fingerprint, ?object $regressionOf, int $occurrences = 1): string
    {
        $lines = [];

        if ($regressionOf !== null) {
            $lines[] = "> **Regression.** This error was filed as #{$regressionOf->issue_number}, which is now closed, and it has happened again.";
            $lines[] = '';
        }

        $lines[] = '**What broke:** '.$error->summary;
        $lines[] = '**Where:** '.$this->where($error);
        if ($error->exceptionClass !== null) {
            $lines[] = '**Exception:** `'.$error->exceptionClass.'`';
        }
        if ($occurrences > 1) {
            $lines[] = "**Occurrences before this could be filed:** {$occurrences}";
        }
        $lines[] = '';

        if ($error->note !== null && trim($error->note) !== '') {
            $lines[] = '**What the operator wants looked at:**';
            $lines[] = '';
            $lines[] = self::fence(trim($error->note));
            $lines[] = '';
        }

        if ($error->results !== null) {
            // A lane reported from the button: the lane's own record IS the report.
            $lines[] = '**The lane\'s results** (the test it ran, both verdicts, what was observed, the steps):';
            $lines[] = '';
            $lines[] = self::fence($error->results);
        } else {
            $lines[] = '**Message:**';
            $lines[] = '';
            $lines[] = self::fence(mb_substr($error->message, 0, 4000));
        }
        $lines[] = '';

        if ($error->trace !== null && $error->trace !== '') {
            $lines[] = '**This app\'s frames:**';
            $lines[] = '';
            $lines[] = self::fence($error->trace);
            $lines[] = '';
        }

        if ($error->context !== []) {
            $lines[] = '**Context:**';
            $lines[] = '';
            $lines[] = self::fence((string) json_encode($error->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'json');
            $lines[] = '';
        }

        $lines[] = '---';
        $lines[] = $error->source === LabError::SOURCE_MANUAL
            ? 'A 0LEARNING filed from the lane\'s "Report as [0L]" button (`App\\Lab\\Feedback\\ZeroLearningReporter`), fingerprint `'.substr($fingerprint, 0, 12).'`. '
                .'Pressing it again on this lane links this issue instead of filing another. Close this when it is dealt with: '
                .'a press after that files a new [0L] that links this one.'
            : 'A 0LEARNING filed by flabs (`App\\Lab\\Feedback\\ZeroLearningReporter`), fingerprint `'.substr($fingerprint, 0, 12).'`. '
                .'Repeats of this error are added here as comments, not as new issues. Close this when it is fixed: '
                .'if it happens again, flabs files a new [0L] that links this one as a regression.';
        $lines[] = '';
        $lines[] = '**To have the configured reviewer work it:** run `/process-0l <this issue number>` in its terminal.';

        return implode("\n", $lines);
    }

    private function repeatBody(LabError $error, object $row): string
    {
        return implode("\n", [
            "**Seen again** — {$row->uncommented} more time(s) since the last note here, {$row->occurrences} in total.",
            '',
            '**Latest:** '.$this->where($error),
            '',
            self::fence(mb_substr($error->message, 0, 1500)),
        ]);
    }

    /** @param array{number:int,url:string}|null $issue */
    private function dmText(LabError $error, string $title, ?array $issue, ?string $filingError, ?object $regressionOf, int $previouslyUnfiled = 0): string
    {
        $lines = [];

        if ($issue !== null) {
            $lines[] = $regressionOf !== null
                ? "FLABS [0L] REGRESSION — #{$issue['number']} (was #{$regressionOf->issue_number}, closed)"
                : "FLABS [0L] — new lab error filed as #{$issue['number']}";
            $lines[] = $issue['url'];
            if ($previouslyUnfiled > 0) {
                $lines[] = "(It could not be filed earlier; it has happened {$previouslyUnfiled} time(s).)";
            }
        } else {
            $lines[] = 'FLABS [0L] — a lab error that could NOT be filed on GitHub';
            $lines[] = 'Filing failed: '.$filingError;
            $lines[] = 'The whole error is below instead. The next occurrence tries to file it again.';
        }

        $lines[] = '';
        $lines[] = $title;
        $lines[] = 'Where: '.$this->where($error);
        if ($error->exceptionClass !== null) {
            $lines[] = 'Exception: '.$error->exceptionClass;
        }
        if ($error->note !== null && trim($error->note) !== '') {
            $lines[] = 'Operator note: '.trim($error->note);
        }
        $lines[] = '';
        $lines[] = mb_substr($error->message, 0, $issue === null ? 4000 : 1200);

        if ($issue === null && $error->trace) {
            $lines[] = '';
            $lines[] = $error->trace;
        }

        $lines[] = '';
        $lines[] = $issue !== null
            ? 'The issue has the trace and the context. Repeats go there as comments, not to this inbox. Work it with /process-0l '.$issue['number'].'.'
            : 'Context: '.json_encode($error->context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return implode("\n", $lines);
    }

    private function where(LabError $error): string
    {
        $c = $error->context;
        $parts = [];

        if (isset($c['lane_id'])) {
            $parts[] = 'lane #'.$c['lane_id'].(isset($c['lane']) ? ' ('.$c['lane'].')' : '');
        }
        if (isset($c['test_id'])) {
            $parts[] = 'test #'.$c['test_id'].(isset($c['test']) ? ' "'.$c['test'].'"' : '');
        }
        if (isset($c['turn_id'])) {
            $parts[] = 'Overseer turn #'.$c['turn_id'];
        }
        if (isset($c['url'])) {
            $parts[] = $c['url'];
        }

        return $parts === [] ? $error->source : implode(' · ', $parts);
    }

    /**
     * A fenced block that the content cannot close. A message can carry a model's
     * output, backticks included, and a fence it closes early turns the rest of
     * the issue into markdown someone else wrote.
     */
    private static function fence(string $content, string $lang = 'text'): string
    {
        preg_match_all('/`+/', $content, $runs);
        $longest = max([0, ...array_map('strlen', $runs[0])]);
        $ticks = str_repeat('`', max(3, $longest + 1));

        return $ticks.$lang."\n".$content."\n".$ticks;
    }
}
