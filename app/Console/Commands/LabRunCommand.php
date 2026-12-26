<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Coverage;
use App\Lab\FlowTools;
use App\Lab\Hermetic;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Run tests from the command line -- through the SAME lanes the pages run.
 *
 * ## One run path
 *
 * This used to call `LabRunner` directly, so CI measured a run that no page
 * could produce and wrote nothing a page could show. It now starts runs with
 * `LabRuns`, on the sync queue, so a CLI run is a row in the test's history with
 * the same verdicts, the same activity and the same findings as one started
 * from its page.
 *
 * ## Which lanes
 *
 * A test's own lanes, in their configured order. `--lane` names lanes for this
 * invocation instead (missing configurations become defined test lanes), and
 * `--reference` runs each flow test's reference graph as a control on PHP.
 *
 * ## Green is a statement about the whole flow lab
 *
 * Coverage is computed from the lanes THIS invocation ran. A partial run never
 * claims green: running one test cannot establish a statement about every kind.
 */
final class LabRunCommand extends Command
{
    protected $signature = 'lab:run
        {tests?* : Test ids, keys (test-12) or slugs (intake-triage); omit to run every approved flow test}
        {--lane=* : runtime:model[@usd] or runtime:reference:graph, instead of each test\'s own lanes; @usd overrides a website lane\'s per-page build limit (php:claude-opus-5-5@2.50)}
        {--reference : Run each flow test\'s reference graph as a control, on php}
        {--guidance= : A steer for the builder, recorded on the run}
        {--review-policy=model : model, or checks for zero-paid website references and the Node flow-ux-v1 control}
        {--candidate=* : Installed Composer candidate repository for advisor tests only; repeat to select more than one; omitted means the plain showcase host}
        {--require-wire : Fail rather than falling back to the in-process tool path}
        {--no-learnings : Do not file 0L reports}';

    protected $description = 'Run tests through their lanes and report what the agent could and could not do.';

    public function handle(): int
    {
        $store = new LabTests;
        $handles = (array) $this->argument('tests');
        $partial = $handles !== [];

        $tests = $partial
            ? array_map(static fn (string $h): ?array => $store->resolve($h), $handles)
            : $store->approved(TestSpec::LAB_FLOW);

        if (in_array(null, $tests, true)) {
            $this->error('No such test: '.implode(', ', array_values(array_filter(
                $handles,
                static fn (string $h): bool => $store->resolve($h) === null,
            ))));

            return self::FAILURE;
        }

        if ($this->option('candidate') !== [] && array_filter($tests, static fn (array $test): bool => ($test['kind'] ?? null) !== 'advisor') !== []) {
            $this->error('--candidate is supported only for explicitly requested advisor tests.');

            return self::FAILURE;
        }
        try {
            AdvisorCandidates::selected((array) $this->option('candidate'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Before the hermetic setup below, which writes to the database: a run
        // that cannot start must leave nothing behind.
        if (! $this->candidatesReady($tests)) {
            return self::FAILURE;
        }

        // Close the box BEFORE anything runs. The first full sweep failed three
        // scenarios on DNS, an empty table and a missing model config, and
        // reported all three as defects in the agent's graphs -- a harness
        // blaming its subject for its own environment.
        Hermetic::install();
        config([
            'queue.default' => 'sync',
            'lab.file_learnings' => ! $this->option('no-learnings'),
        ]);

        $tools = FlowTools::resolve(require: (bool) $this->option('require-wire'));

        $this->line('');
        $this->line('  <options=bold>flabs</>');
        $this->line('  tools: <options=bold>'.count($tools->tools).'</> via <options=bold>'.$tools->mode().'</>');

        if ($tools->gap() !== null) {
            // Stated every run, never buried. A result obtained through the
            // fallback is a weaker claim, and a report that did not say so
            // would be overstating itself.
            $this->line('  <fg=yellow>gap:</> '.wordwrap($tools->gap(), 96, "\n       "));
        }

        $this->line('');

        $runs = new LabRuns;
        $coverage = new Coverage;
        $lanes = [];

        foreach ($tests as $test) {
            $this->line('  <options=bold>'.($test['slug'] ?? $test['key']).'</> — '.$test['title']);

            try {
                $run = $this->start($runs, $test);
            } catch (RuntimeException $e) {
                $this->line('    <fg=red>refused</>  '.$e->getMessage());
                $lanes[] = ['status' => 'failed', 'structural' => 'fail', 'semantic' => null];
                $this->line('');

                continue;
            }

            foreach ($runs->find($run['id'])['lanes'] as $lane) {
                $this->renderLane($lane);
                $lanes[] = $lane;

                $report = $lane['report'] ?? [];
                if (($lane['structural'] ?? null) === 'pass' && $test['lab'] === TestSpec::LAB_FLOW) {
                    $coverage->record($test['key'], (array) ($report['kinds_used'] ?? []), ($lane['semantic'] ?? null) === 'pass');
                }
            }

            $this->line('  <fg=gray>run:</> '.url($run['url']));
            $this->line('');
        }

        return $this->renderCoverage($coverage, $lanes, $partial || $this->option('lane') !== []);
    }

    /**
     * Refuse the whole invocation when a required candidate is absent, naming
     * every gap at once. A test that cannot run anyway (unapproved, or changed
     * since approval) is left to LabRuns, whose refusal is the accurate one.
     *
     * @param  list<array<string,mixed>>  $tests
     */
    private function candidatesReady(array $tests): bool
    {
        $items = [];
        foreach ($tests as $test) {
            try {
                LabRuns::assertRunnable((int) $test['id']);
            } catch (RuntimeException) {
                continue;
            }
            $items[] = ['test' => $test, 'lanes' => $this->requestedLanes()];
        }

        $verdict = (new BenchmarkCandidates)->preflight($items);
        if ($verdict['ready']) {
            return true;
        }

        $this->line('');
        $this->line('  <fg=red;options=bold>REFUSED</> before anything ran: nothing was started, changed or spent.');
        if ($verdict['missing'] !== []) {
            $this->line('  Missing required candidates: '.implode(', ', $verdict['missing']));
            foreach ($verdict['install'] as $command) {
                $this->line('    '.OutputFormatter::escape($command));
            }
        }
        foreach ($verdict['undetermined'] as $problem) {
            $this->line('  Required candidates cannot be determined for '.OutputFormatter::escape($problem));
        }
        $this->line('');

        return false;
    }

    /**
     * The lanes this invocation will run, or null for each test's configured lanes.
     *
     * @return list<array<string,mixed>>|null
     */
    private function requestedLanes(): ?array
    {
        if ($this->option('reference')) {
            return [['runtime' => 'php', 'builder' => LaneCatalog::BUILDER_REFERENCE, 'reference' => 'graph']];
        }

        return $this->option('lane') !== [] ? LaneCatalog::parse(implode(',', (array) $this->option('lane'))) : null;
    }

    /**
     * @param  array<string,mixed>  $test
     * @return array<string,mixed>
     */
    private function start(LabRuns $runs, array $test): array
    {
        $guidance = (string) ($this->option('guidance') ?? '');
        $reviewPolicy = (string) $this->option('review-policy');

        if ($this->option('reference')) {
            return $runs->queueConfigurations($test['id'], [['runtime' => 'php', 'builder' => LaneCatalog::BUILDER_REFERENCE, 'reference' => 'graph']], $guidance, reviewPolicy: $reviewPolicy, advisorCandidates: (array) $this->option('candidate'));
        }

        if ($this->option('lane') !== []) {
            return $runs->queueConfigurations($test['id'], LaneCatalog::parse(implode(',', (array) $this->option('lane'))), $guidance, reviewPolicy: $reviewPolicy, advisorCandidates: (array) $this->option('candidate'));
        }

        return $runs->queue($test['id'], null, $guidance, $reviewPolicy, (array) $this->option('candidate'));
    }

    /** @param array<string,mixed> $lane */
    private function renderLane(array $lane): void
    {
        $this->line('    <options=bold>'.$lane['label'].'</>  '.$lane['status']);
        $candidate = SiteGuideVersion::describe(is_array($lane['stack'] ?? null) ? $lane['stack'] : null);
        if ($candidate !== null) {
            $this->line('      <fg=yellow;options=bold>'.$candidate.'</>');
        }

        // The two verdicts are printed on SEPARATE LINES and never combined.
        // "It built a valid graph" and "the graph does what was asked" fail
        // independently, and which one failed is the only part a reader can act
        // on.
        foreach (['structural', 'semantic'] as $label) {
            $outcome = (string) ($lane[$label] ?? 'unknown');
            $colour = match ($outcome) {
                'pass' => 'green',
                'fail' => 'red',
                default => 'yellow',
            };

            $this->line(sprintf(
                '      <fg=%s>%-8s</> %-10s %s',
                $colour,
                strtoupper($outcome),
                $label,
                wordwrap((string) ($lane[$label.'_reasoning'] ?? $lane['error'] ?? ''), 84, "\n                            "),
            ));
        }

        $kinds = (array) ($lane['report']['kinds_used'] ?? []);
        if ($kinds !== []) {
            $this->line('      <fg=gray>kinds:</>    '.implode(', ', $kinds));
        }
    }

    /** @param list<array<string,mixed>> $lanes */
    private function renderCoverage(Coverage $coverage, array $lanes, bool $partial): int
    {
        $summary = $coverage->summary();
        $clean = count(array_filter($lanes, static fn (array $l): bool => ($l['status'] ?? null) === 'clean'));
        $built = count(array_filter($lanes, static fn (array $l): bool => ($l['structural'] ?? null) === 'pass'));

        $this->line('  <options=bold>coverage</>');
        $this->line(sprintf('    lanes built: %d/%d   <fg=gray>(graph holds together and runs)</>', $built, count($lanes)));
        $this->line(sprintf('    lanes clean: %d/%d   <fg=gray>(and did what was asked)</>', $clean, count($lanes)));
        $this->line('');

        // TWO NUMBERS, never merged -- the same discipline as the two verdicts.
        $this->line(sprintf('    <fg=%s>kinds BUILT with:</> %d/%d', $summary['buildGreen'] ? 'green' : 'yellow', $summary['built'], $summary['total']));

        if ($summary['notBuilt'] !== []) {
            $this->line('      <fg=yellow>never built:</>   '.implode(', ', $summary['notBuilt']));
        }

        $this->line(sprintf('    <fg=%s>kinds fully covered:</> %d/%d', $summary['green'] ? 'green' : 'red', $summary['covered'], $summary['total']));

        if ($summary['missing'] !== []) {
            $this->line('      <fg=red>not covered:</>   '.implode(', ', $summary['missing']));
        }

        // The denominator's edges, printed every run. Excluding a kind is
        // defensible; excluding it silently is not.
        $this->line('    <fg=gray>excluded:</>        '.implode(', ', array_keys(Coverage::UNCOVERABLE))
            .' <fg=gray>(see Coverage::UNCOVERABLE for why)</>');
        $this->line('');

        if ($partial) {
            $this->line('  <fg=yellow>partial run — green is only meaningful over every approved flow test on its own lanes.</>');

            return $clean === count($lanes) ? self::SUCCESS : self::FAILURE;
        }

        if ($summary['green']) {
            $this->line('  <fg=green;options=bold>GREEN</> — every coverable node kind was used in a lane that passed BOTH verdicts.');

            return self::SUCCESS;
        }

        if ($summary['buildGreen']) {
            $this->line('  <fg=yellow;options=bold>BUILD GREEN</> — the agent built a working graph with every coverable kind.');
            $this->line('  <fg=red>Not fully green:</> some workflows did not do what was asked. See the semantic verdicts.');

            return self::FAILURE;
        }

        $this->line('  <fg=red;options=bold>NOT GREEN</> — some kinds were never built with at all.');

        return self::FAILURE;
    }
}
