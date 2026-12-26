<?php

declare(strict_types=1);

namespace App\Lab;

use DateTimeInterface;

/**
 * Turn a finished run into a 0L on disk — the ONE copy of that decision.
 *
 * ## Why this class exists at all
 *
 * The logic lived inside `LabRunCommand`, so only the CLI ever filed anything.
 * A run started from the page produced a verdict, showed it, and left no trace:
 * close the tab and the result was gone. The Findings tab was therefore always
 * a record of CLI runs only, which is not what it looked like.
 *
 * Moving it here rather than copying it into the job is the point. Two copies of
 * "what is worth filing, and how is it worded" agree until someone changes one,
 * and the drift is invisible — the CLI and the UI would simply disagree about
 * what happened, each of them internally consistent.
 *
 * ## Every run is filed, not only the failures
 *
 * The old rule was `if ($report->isClean()) continue;`. That is defensible for a
 * nightly sweep and wrong for a lab someone is sitting in front of: you press
 * run, it passes, and there is nothing to point at afterwards. A pass is also a
 * result, and "this scenario passed on this date, over this tool path" is
 * exactly the kind of claim that is worth having in six months.
 *
 * ## The boilerplate must not outrank the verdict
 *
 * `whyItMatters` is fixed text chosen by which verdict failed, and it sat
 * directly under a `reasoning` line that could say something weaker. A reviewer
 * flagged a real instance: the boilerplate asserted the graph "does the wrong
 * thing" while the evidence underneath said the brief "does not explicitly ask
 * for" the behaviour. Those are different claims — one is a defect, the other
 * is a gap in the expectation — and the headline is what gets acted on.
 *
 * That is this estate's most-repeated defect shape: a structured field and a
 * sentence beside it disagreeing, with only the sentence being read. The
 * wording now names both readings and points at the verdict, rather than
 * picking the stronger one on the reader's behalf.
 *
 * A clean run is filed at `info` and says plainly that it passed, so it can be
 * skimmed past. It does not compete with a real finding for attention, and the
 * severity is what keeps the channel readable — not the absence of the record.
 */
final class LearningFiler
{
    /**
     * File one report and return the 0L's id, or null if nothing was written.
     *
     * The ID is the point: the caller hands it straight to the surface the
     * person is looking at, so a result appears where the run happened rather
     * than in a list they have to go and search.
     */
    public function file(RunReport $report, DateTimeInterface $now, DateTimeInterface $observedAt): ?string
    {
        $clean = $report->isClean();

        $evidence = $this->evidence($report);

        $learning = $clean
            ? new Learning(
                title: $report->test->title.' — passed',
                whatWasLearned: 'Both verdicts passed. '.$report->semantic->reasoning,
                evidence: $evidence,
                whyItMatters: 'A pass is a result too. Recorded so "this scenario worked on this date, '
                    .'over this tool path, against these package versions" is answerable later — which is '
                    .'the question asked whenever something starts failing and nobody can say when it last '
                    .'did not.',
                observedAt: $observedAt,
                whatShouldChange: null,
                severity: Learning::SEVERITY_INFO,
                languages: ['php'],
            )
            : $this->failure($report, $observedAt, $evidence);

        $path = $learning->write($now);

        // The id `LearningStore` finds a 0L by -- `0L-0001`, from its frontmatter
        // -- and NOT the file's basename. This returned the basename
        // (`0L-0001-<slug>`), so the page handed a filed finding an id that
        // annotate, dismiss and review could never find.
        preg_match('/^0L-\d+/', basename($path), $m);

        return $m[0] ?? basename($path, '.md');
    }

    /** A failing run, worded by WHICH verdict failed — they mean different things. */
    private function failure(RunReport $report, DateTimeInterface $observedAt, array $evidence): Learning
    {
        $failed = $report->structural->passed() ? 'semantic' : 'structural';
        $verdict = $report->structural->passed() ? $report->semantic : $report->structural;

        return new Learning(
            title: $report->test->title.' — '.$failed.' verdict failed',
            whatWasLearned: $verdict->reasoning,
            evidence: $evidence,
            whyItMatters: $failed === 'structural'
                ? 'The agent was handed the node kinds and their ports through the authoring API and still '
                    .'produced a graph that does not hold together. That points at the API rather than at the '
                    .'model: an authoring surface exists to make this class of mistake unrepresentable.'
                : 'The graph is valid and the semantic verdict did not pass. That is the class of failure a '
                    .'schema check cannot see, and the reason the expectation is written before the run rather '
                    .'than inferred from the output afterwards. Read the verdict above before acting on this: '
                    .'"the graph did the wrong thing" and "the expectation did not cover this" both land here, '
                    .'and only the first is a defect.',
            observedAt: $observedAt,
            whatShouldChange: null,
            severity: $failed === 'structural' ? Learning::SEVERITY_NOTABLE : Learning::SEVERITY_INFO,
            languages: ['php'],
        );
    }

    /**
     * @return list<string>
     */
    private function evidence(RunReport $report): array
    {
        $verdict = $report->structural->passed() ? $report->semantic : $report->structural;

        $evidence = $verdict->evidence;
        $evidence[] = 'tool path: '.$report->mode;

        if ($report->gap !== null) {
            $evidence[] = 'gap: '.$report->gap;
        }

        if ($report->kindsUsed !== []) {
            $evidence[] = 'kinds used: '.implode(', ', $report->kindsUsed);
        }

        if ($evidence === []) {
            $evidence[] = 'no evidence was captured, which is itself worth noting';
        }

        return $evidence;
    }
}
