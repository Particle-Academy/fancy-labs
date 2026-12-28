<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Decide whether a package's release may be certified, and build the certificate.
 *
 * ## What covers a package (owner, 2026-11-10)
 *
 * Suites are not per package. A test, or a BENCHMARK (a named bundle of tests),
 * covers every package it exercises:
 *
 * - **declared by its lanes:** an approved test with a lane on a package's
 *   runtime covers it (CertifiedPackages), so a test that has never run is still
 *   known to cover it and is reported as "never run";
 * - **derived from what it used:** any settled run in the test's history recorded the
 *   package in `used` (UsedPackages: the lane's roots and their installed
 *   dependency closure, or a generated project's lockfiles and imports);
 * - **inherited from a predecessor:** amendments and superseding tests retain
 *   their predecessors' declared and observed coverage, but never their passes;
 * - **declared by a benchmark:** a benchmark naming the package covers it
 *   through every one of its tests.
 *
 * A benchmark that covers a package is certified WHOLE: every test in it must
 * pass. Each test that uses the package must pass on a run whose `used` shows
 * the package at exactly the commit being certified. Covered by nothing is
 * still refused (strict: no lab suite, no release).
 *
 * ## What counts as a passing run
 *
 * A row in the test's history (`lab_runs`) against the digest it is approved
 * with now, whose lanes are LINKED to the test's defined lanes (an unlinked lane
 * is a run the test's page reads as "never run"). The LATEST such run decides; a
 * later failure is not outvoted by an earlier pass.
 *
 * Every missing or failing test is reported, not only the first.
 *
 * ## Which verdicts count (JudgingPolicy)
 *
 * By default a lane passes when it settled `clean`. A package the owner ruled
 * onto STRUCTURAL judging (fancy-cms, q_37123c1a, 2026-11-12) passes a lane that
 * finished with a structural `pass`, whatever its semantic outcome. The
 * certificate records `judged` (and `judged_ruling` when it is not `full`).
 *
 * ## Which lanes count (JudgingPolicy, model lanes)
 *
 * A package may exclude MODEL lanes (fancy-cms, q_67be4e16, 2026-11-13): they
 * neither make a test cover it nor have to pass for it, and a test with only
 * model lanes is out of its plan even inside a covering benchmark. Every check
 * above then runs on the lanes that remain. The certificate records
 * `model_lanes` and every ruling in `judged_rulings`.
 *
 * ## Specimens (every package)
 *
 * A specimen lane (a reference page with a planted defect) passes when exactly
 * its planted defect was caught and nothing else was: Specimens says how, and a
 * refusal names what a specimen missed or what else fired.
 */
final class LabCertification
{
    public const SETTLED = ['clean', 'failed', 'unjudged', 'cancelled'];

    /** @var array<string, array<int, list<array{status:string, structural:?string, builder:string, runtime:string, used:list<array<string,mixed>>, failures:list<array<string,mixed>>|null}>>> */
    private array $runs = [];

    /** @var array<int, list<array<string,mixed>>> */
    private array $lineages = [];

    private ?CoverageIndex $coverage = null;

    private ?array $approved = null;

    private ?array $configuredLanes = null;

    private ?array $benchmarks = null;

    private ?CoverageApplicability $applicability = null;

    /**
     * @return array{refusals: list<string>, certificate: array<string,mixed>|null}
     */
    public function evaluate(string $package, string $version, string $commit): array
    {
        $commit = strtolower($commit);
        $plan = $this->plan($package);
        $policy = JudgingPolicy::for($package);

        if ($plan['tests'] === []) {
            return ['refusals' => ["no lab suite: no approved test or benchmark covers {$package} -- none declares it, and no run has used it."], 'certificate' => null];
        }

        $refusals = [];
        $cited = [];
        $knownRedCited = [];
        $paid = 0;
        $marks = (new KnownRed)->all();

        // runsFor intentionally retains settled evidence only. Before citing a
        // run, inspect its complete recorded lane set, not just that projection.
        $complete = [];
        $incomplete = static function (int $runId, array $test) use ($package, &$complete): ?string {
            $run = DB::table('lab_runs')->where('id', $runId)->first(['state', 'lane_order', 'lab']);
            if ($run === null) {
                return "run {$runId} is missing.";
            }
            $rows = DB::table('lab_lanes')->where('run_id', $runId)->orderBy('id')
                ->get(['id', 'id as lane_id', 'run_id', 'status', 'runtime', 'builder', 'model', 'reference',
                    'structural_outcome', 'semantic_outcome', 'stack', 'used', 'report'])->all();
            $order = json_decode((string) $run->lane_order);
            if (! is_array($order) || array_filter($order, static fn ($id): bool => ! is_int($id) || $id < 1) !== []) {
                return "run {$runId} has an invalid lane order.";
            }
            $ids = array_map(static fn (object $row): int => (int) $row->id, $rows);
            foreach ($order as $id) {
                if (! in_array($id, $ids, true)) {
                    return "run {$runId} is missing listed lane {$id}.";
                }
            }
            $counted = array_filter($rows, static fn (object $row): bool => JudgingPolicy::counts($package, (array) $row));
            if ($counted === []) {
                return "run {$runId} has no policy-counted lanes.";
            }
            $unsettled = static fn (object $row): bool => ! in_array($row->status, self::SETTLED, true);
            $pending = array_filter($counted, $unsettled);
            if ($pending !== []) {
                return "run {$runId} has unsettled counted ".implode('; ', array_map(
                    static fn (object $row): string => "lane {$row->id} ({$row->runtime}:{$row->builder}) is {$row->status}", $pending,
                )).'.';
            }
            // CMS may finish its references before an excluded model. A
            // running parent with no unfinished lane at all is inconsistent.
            if ($run->state !== 'done' && array_filter($rows, $unsettled) === []) {
                return "run {$runId} is inconsistent: parent state {$run->state} but all its lanes are settled.";
            }

            // A linked measured row selects the run. Its other counted rows
            // must not disappear from the verdict because a link is absent.
            $complete[$runId] = [];
            foreach ($counted as $row) {
                $stack = $row->stack === null ? [] : (json_decode((string) $row->stack, true) ?: []);
                $report = $row->report === null ? [] : (json_decode((string) $row->report, true) ?: []);
                $used = UsedPackages::ofLane($row->used === null ? null : json_decode((string) $row->used, true), $stack, (string) $row->builder);
                $used = app(PythonCoverageCorrections::class)->apply($test, $row, $used, $package);
                $complete[$runId][] = [
                    'status' => (string) $row->status, 'builder' => (string) $row->builder, 'runtime' => (string) $row->runtime,
                    'model' => $row->model === null ? null : (string) $row->model,
                    'reference' => $row->reference === null ? null : (string) $row->reference,
                    'structural' => $row->structural_outcome === null ? null : (string) $row->structural_outcome,
                    'semantic' => $row->semantic_outcome === null ? null : (string) $row->semantic_outcome,
                    'used' => $used,
                    'attempted_engine' => ($stack['engine']['provenance'] ?? null) === 'flow-attempt-unmeasured'
                        ? $stack['engine'] : null,
                    'specimen' => Specimens::planted((string) $run->lab, (string) $row->builder, $row->reference === null ? null : (string) $row->reference),
                    'failures' => is_array($report['failures'] ?? null) ? array_values($report['failures']) : null,
                    'errors' => array_values(array_map(static fn (array $check): string => (string) ($check['code'] ?? ''),
                        array_filter(is_array($report['checks'] ?? null) ? $report['checks'] : [], static fn ($check): bool => is_array($check) && ($check['severity'] ?? null) === 'error'))),
                    'gates_hit' => array_values(array_filter((array) ($report['site']['gates_hit'] ?? []), 'is_string')),
                ];
            }

            return null;
        };

        foreach ($plan['tests'] as $item) {
            $test = $item['test'];
            // Only the lanes that count toward THIS package (JudgingPolicy: a
            // package may exclude model lanes, fancy-cms by q_67be4e16).
            $runs = $this->runsFor($test, $package);
            $label = "test {$test['key']}".($item['benchmarks'] !== [] ? ' (benchmark '.implode(', ', $item['benchmarks']).')' : '');

            // KNOWN-RED (owner, 2026-11-11, as corrected): it never certifies
            // anything. It blocks ONLY its finding's own package (S11 blocks
            // fancy-cms), and only while it is red. For every other package it
            // does not block, provided every failure is that finding's. A
            // failure the finding does not explain blocks every package.
            $mark = $marks[(int) $test['id']] ?? null;
            if ($mark !== null) {
                $finding = $mark['finding_id'];
                $own = (string) (KnownRed::findings()[$finding]['package'] ?? '');
                if ($runs === []) {
                    $refusals[] = "{$label} is known-red against {$finding} but has never run, so nothing shows its failures are only {$finding}'s ({$test['title']}).";

                    continue;
                }
                $runId = max(array_keys($runs));
                if (($why = $incomplete($runId, $test)) !== null) {
                    $refusals[] = "{$label} {$why}";

                    continue;
                }
                $lanes = $complete[$runId];
                $statuses = array_unique(array_column($lanes, 'status'));

                if ($statuses === ['clean']) {
                    $knownRedCited[] = ['test' => $test['key'], 'finding' => $finding, 'run_id' => $runId, 'result' => 'clean'];

                    continue;
                }

                $failures = [];
                foreach ($lanes as $lane) {
                    if ($lane['status'] !== 'clean' && $lane['failures'] === null) {
                        $refusals[] = "{$label} is known-red against {$finding}, but run {$runId} recorded no failures to check against it ({$test['title']}).";

                        continue 2;
                    }
                    $failures = [...$failures, ...($lane['failures'] ?? [])];
                }
                $unexplained = KnownRed::unexplained($finding, $failures);
                if ($failures === [] || $unexplained !== []) {
                    $refusals[] = "{$label} is known-red against {$finding}, but run {$runId} also failed on checks {$finding} does not explain: "
                        .implode('; ', array_map(static fn (array $f): string => '['.($f['check'] ?? '?').'] '.mb_substr((string) ($f['detail'] ?? ''), 0, 120), array_slice($unexplained ?: [['check' => 'status', 'detail' => 'settled '.implode(', ', $statuses).' with no recorded failure']], 0, 4)))
                        ." ({$test['title']}).";

                    continue;
                }
                if ($own === $package) {
                    $refusals[] = "{$label} is known-red against {$finding}, and {$finding} is {$package}'s own finding: it blocks {$package} until it passes (run {$runId} settled ".implode(', ', $statuses).", {$test['title']}).";

                    continue;
                }
                $knownRedCited[] = ['test' => $test['key'], 'finding' => $finding, 'run_id' => $runId, 'result' => 'failed'];

                continue;
            }

            if ($item['uses'] && ! $item['applicability']['can_load']) {
                $refusals[] = "{$label}: no configured lane can load {$package}. ".$item['applicability']['reason']
                    .' This coverage-map requirement needs review; running another candidate cannot satisfy it.';

                continue;
            }

            if ($item['uses']) {
                // Runs that used THIS commit; within one, only its lanes that did.
                $candidates = [];
                foreach ($runs as $runId => $lanes) {
                    $matching = array_values(array_filter($lanes, fn (array $l): bool => self::usedAt($l, $package, $commit)));
                    if ($matching !== []) {
                        $candidates[$runId] = $matching;
                    }
                }

                // A failure before package observation cannot silently fall
                // back to an older passing run. A run explicitly measuring a
                // different commit remains evidence about that other commit.
                if ($candidates !== []) {
                    $lastMeasured = max(array_keys($candidates));
                    foreach (array_reverse($runs, true) as $laterId => $later) {
                        if ($laterId <= $lastMeasured) {
                            continue;
                        }
                        $observed = array_filter($later, static fn (array $lane): bool => count(array_filter(
                            $lane['used'], static fn (array $used): bool => ($used['repo'] ?? null) === $package
                                && preg_match('/^[0-9a-f]{40}$/i', (string) ($used['reference'] ?? '')) === 1,
                        )) > 0);
                        if ($observed === []) {
                            $refusals[] = "{$label} did not record {$package} at {$commit} in run {$laterId}, settled "
                                .implode(', ', array_column($later, 'status'))."; an earlier pass cannot replace missing evidence ({$test['title']}).";

                            continue 2;
                        }
                    }
                }

                if ($candidates === []) {
                    $refusals[] = "{$label} never run on {$commit} ({$test['title']}).";

                    continue;
                }
            } else {
                // In a covering benchmark but does not exercise the package: the
                // benchmark is certified whole, so its latest run must be green.
                $candidates = $runs;

                if ($candidates === []) {
                    $refusals[] = "{$label} never run ({$test['title']}); a benchmark is certified whole.";

                    continue;
                }
            }

            $runId = max(array_keys($candidates));
            if (($why = $incomplete($runId, $test)) !== null) {
                $refusals[] = "{$label} {$why}";

                continue;
            }
            if ($item['uses']) {
                foreach ($complete[$runId] as $lane) {
                    $attempt = $lane['attempted_engine'] ?? null;
                    if (is_array($attempt) && ($attempt['repo'] ?? null) === $package
                        && strtolower((string) ($attempt['reference'] ?? '')) === $commit) {
                        $refusals[] = "{$label}: run {$runId} has an unmeasured attempted {$lane['runtime']} engine {$package} at {$commit}; another measured package or sibling cannot replace it.";

                        continue 2;
                    }
                    if ($lane['used'] !== [] || JudgingPolicy::passes($package, $lane)) {
                        continue;
                    }
                    $capability = ($this->applicability ??= new CoverageApplicability)->assess($package, $test, [
                        array_intersect_key($lane, array_flip(['runtime', 'builder', 'model', 'reference'])),
                    ]);
                    if ($capability['can_load']) {
                        $refusals[] = "{$label}: run {$runId} has an unmeasured counted {$lane['runtime']}:{$lane['builder']} lane settled {$lane['status']}; it could load {$package}, so a measured sibling cannot replace its missing evidence.";

                        continue 2;
                    }
                }
                $candidates[$runId] = array_values(array_filter($complete[$runId], fn (array $lane): bool => self::usedAt($lane, $package, $commit)));
                if ($candidates[$runId] === []) {
                    $refusals[] = "{$label}: run {$runId} no longer records {$package} at {$commit}; its evidence changed during inspection.";

                    continue;
                }
            } else {
                $candidates[$runId] = $complete[$runId];
            }
            $statuses = array_column($candidates[$runId], 'status');
            if ($package === 'prism-graph' && $item['uses']) {
                $different = [];
                foreach ($candidates[$runId] as $lane) {
                    foreach ($lane['used'] as $used) {
                        if (($used['repo'] ?? null) === $package && strtolower((string) ($used['reference'] ?? '')) === $commit
                            && ltrim((string) ($used['version'] ?? ''), 'v') !== ltrim($version, 'v')) {
                            $different[] = (string) ($used['version'] ?? 'unknown');
                        }
                    }
                }
                if ($different !== []) {
                    $refusals[] = "{$label}: run {$runId} installed as ".implode(', ', array_unique($different))."; that evidence cannot certify {$package} {$version}.";

                    continue;
                }
            }
            // Which verdicts a lane must pass is the package's JudgingPolicy:
            // `clean` by default, a finished structural pass where the owner ruled so.
            $failing = array_filter($candidates[$runId], static fn (array $l): bool => ! JudgingPolicy::passes($package, $l));

            if ($failing !== []) {
                $structural = match ($policy['judged']) {
                    JudgingPolicy::STRUCTURAL => ' (judged structural: structural '.implode(', ', array_map(static fn (array $l): string => $l['structural'] ?? 'not recorded', $candidates[$runId])).')',
                    // SCORED (q_f70eadc9): say which half was missing on each lane.
                    JudgingPolicy::SCORED => ' (judged scored: '.implode('; ', array_map(static fn (array $l): string => 'structural '.($l['structural'] ?? 'not recorded').', semantic '.($l['semantic'] ?? 'not recorded'), $failing)).')',
                    default => '',
                };
                // A failing specimen says how: what it missed, or what else fired.
                $specimens = array_values(array_filter(array_map(
                    static fn (array $l): ?string => ($l['specimen'] ?? null) === null ? null
                        : "specimen {$l['reference']} ".Specimens::refusal($policy['judged'], $l),
                    $failing,
                )));
                $specimenNote = $specimens === [] ? '' : '; '.implode('; ', $specimens);
                $refusals[] = "{$label} failed".($item['uses'] ? " on {$commit}" : '').": run {$runId} settled ".implode(', ', $statuses)."{$structural}{$specimenNote} ({$test['title']}).";

                continue;
            }

            $cited[] = ['id' => $test['key'], 'run_id' => $runId, 'result' => 'pass'];

            foreach ($candidates[$runId] as $lane) {
                foreach ($lane['used'] as $used) {
                    if (($used['repo'] ?? null) === $package && is_string($used['ecosystem'] ?? null)) {
                        $plan['ecosystem'] ??= $used['ecosystem'];
                    }
                }
            }

            if (in_array('model', array_column($candidates[$runId], 'builder'), true)) {
                $paid++;
            }
        }

        if ($refusals === [] && $cited === []) {
            $refusals[] = "every test that covers {$package} is known-red, and a known-red brief never certifies anything.";
        }

        if ($refusals !== []) {
            return ['refusals' => $refusals, 'certificate' => null];
        }

        $entry = CertifiedPackages::find($package);

        return ['refusals' => [], 'certificate' => [
            'v' => 1,
            'package' => $package,
            'ecosystem' => $entry['ecosystem'] ?? $plan['ecosystem'],
            'version' => $version,
            'commit' => $commit,
            'lab_commit' => self::labCommit(),
            'benchmarks' => $plan['benchmarks'],
            'tests' => $cited,
            // Every known-red brief the benchmarks held, with its finding: listed
            // so a reader sees what the certificate did NOT rest on.
            'known_red' => $knownRedCited,
            'paid_runs' => $paid,
            // Which verdicts a lane had to pass (JudgingPolicy), and the owner's
            // ruling whenever it is anything but the full bar.
            'judged' => $policy['judged'],
            ...($policy['ruling'] !== null ? ['judged_ruling' => $policy['ruling']] : []),
            // Requirements the owner retired, with the test that replaced each and the rulings.
            ...($plan['retired'] !== [] ? ['retired_coverage' => $plan['retired']] : []),
            // Every ruling the policy rests on, and whether model lanes counted.
            ...($policy['rulings'] !== [] ? ['judged_rulings' => $policy['rulings']] : []),
            'model_lanes' => $policy['model_lanes'],
            // The model ids whose lanes never counted (charlotte: claude-sonnet-5, q_f70eadc9).
            ...($policy['excluded_models'] !== [] ? ['excluded_models' => $policy['excluded_models']] : []),
            'issued_at' => now()->utc()->toIso8601ZuluString(),
        ]];
    }

    /**
     * Everything that must pass for a package, and why each test is in it.
     *
     * @return array{tests: list<array{test:array<string,mixed>, uses:bool, why:list<string>, benchmarks:list<string>}>, benchmarks: list<string>, ecosystem: ?string, retired: list<array{test:string, from:string, replacement:string, rulings:list<string>}>}
     */
    public function plan(string $package): array
    {
        app(PythonCoverageCorrections::class)->assertBindings($package);
        $entry = CertifiedPackages::find($package);
        $policy = JudgingPolicy::for($package);
        $hasExclusions = $policy['model_lanes'] === JudgingPolicy::EXCLUDED || $policy['excluded_models'] !== [];
        $approved = $this->approvedTests();

        $items = [];
        $ecosystem = null;
        $retiring = [];
        $retirements = app(RetiredCoverage::class);

        foreach ($approved as $id => $test) {
            // Existing owner exclusions still apply to the CURRENT lanes.
            // An empty configuration is not an exclusion: inherited coverage
            // must still refuse missing evidence in that case.
            if ($hasExclusions && ! $this->hasCountedLane($package, $id)
                && $this->configuredLanes($id) !== []) {
                continue;
            }
            $why = [];
            if ($entry !== null && $this->declares($package, $entry, $test)) {
                $why[] = 'declared by its lanes';
            }
            foreach ($this->lineage($test) as $revision) {
                $seen = $this->historicalUse($revision, $package);
                $declares = $entry !== null && $this->declares($package, $entry, $revision);
                if ($seen !== null || $declares) {
                    if ($revision['id'] !== $id) {
                        $why[] = $inherited = "coverage inherited from test {$revision['key']}";
                        if (($entryRetired = $retirements->find($package, (string) $revision['digest'])) !== null) {
                            $retiring[] = ['id' => $id, 'why' => $inherited, 'record' => ['test' => $test['key'], 'from' => $revision['key'],
                                'replacement' => $entryRetired['replacement'], 'rulings' => $entryRetired['rulings']]];
                        }
                    } elseif ($seen !== null) {
                        $why[] = 'used in its run history';
                    }
                    $ecosystem ??= $seen;
                }
            }
            if ($why !== []) {
                $items[$id] = ['test' => $test, 'uses' => true, 'why' => $why, 'benchmarks' => []];
            }
        }

        // An owner-retired requirement ends only while the test that replaced it
        // is itself required here; otherwise the inherited one stands.
        $retired = [];
        $requiredSlugs = array_map(static fn (array $item): ?string => $item['test']['slug'] ?? null, $items);
        foreach ($retiring as $retirement) {
            $replacementId = array_search($retirement['record']['replacement'], $requiredSlugs, true);
            if ($replacementId === false || $replacementId === $retirement['id']) {
                continue;
            }
            $id = $retirement['id'];
            $items[$id]['why'] = array_values(array_diff($items[$id]['why'], [$retirement['why']]));
            if ($items[$id]['why'] === []) {
                unset($items[$id]);
            }
            $retired[] = $retirement['record'];
        }

        $benchmarks = [];
        foreach ($this->benchmarks ??= (new Benchmarks)->all() as $benchmark) {
            $declared = in_array($package, $benchmark['packages'], true);
            $members = array_values(array_filter($benchmark['tests'], static fn (int $id): bool => isset($approved[$id])));

            if (! $declared && array_intersect($members, array_keys($items)) === []) {
                continue;
            }

            $benchmarks[] = $benchmark['slug'];

            foreach ($members as $id) {
                // A member with no configured lane that counts toward the package
                // is not required of it: every lane a model lane, for a package
                // that excludes model lanes (q_67be4e16), or every lane on an
                // excluded model (charlotte's claude-sonnet-5, q_f70eadc9).
                if (! isset($items[$id]) && ! $this->hasCountedLane($package, $id)) {
                    continue;
                }
                $items[$id] ??= ['test' => $approved[$id], 'uses' => false, 'why' => [], 'benchmarks' => []];
                $items[$id]['benchmarks'][] = $benchmark['slug'];
                if ($declared && ! $items[$id]['uses']) {
                    $items[$id]['uses'] = true;
                    $items[$id]['why'][] = "declared by benchmark {$benchmark['slug']}";
                }
            }
        }

        foreach ($items as $id => &$item) {
            $item['applicability'] = $item['uses']
                ? ($this->applicability ??= app(CoverageApplicability::class))->assess($package, $item['test'], $this->configuredLanes($id))
                : ['can_load' => null, 'lanes' => [], 'reason' => 'Benchmark control: it must pass, but is not required to measure this package.'];
        }
        unset($item);
        ksort($items);

        return ['tests' => array_values($items), 'benchmarks' => $benchmarks, 'ecosystem' => $ecosystem, 'retired' => $retired];
    }

    /**
     * Whether a test's configured lanes run this package.
     *
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $test
     */
    private function declares(string $package, array $entry, array $test): bool
    {
        if ($test['lab'] !== $entry['lab'] || ($entry['kind'] !== null && $test['kind'] !== $entry['kind'])) {
            return false;
        }

        foreach ($this->configuredLanes((int) $test['id']) as $lane) {
            if (($entry['runtime'] === null || $lane['runtime'] === $entry['runtime'])
                && (! CertifiedPackages::needsModel($entry) || $lane['builder'] === 'model')
                && JudgingPolicy::counts($package, $lane)) {
                return true;
            }
        }

        return false;
    }

    /** Whether any configured lane of the test counts toward the package (JudgingPolicy::counts). */
    private function hasCountedLane(string $package, int $testId): bool
    {
        foreach ($this->configuredLanes($testId) as $lane) {
            if (JudgingPolicy::counts($package, $lane)) {
                return true;
            }
        }

        return false;
    }

    /** The ecosystem from any counted, settled run of this exact revision. */
    private function historicalUse(array $test, string $package): ?string
    {
        return $this->coverageIndex([(int) $test['id'] => $test])->historicalUse((int) $test['id'], $package);
    }

    private function approvedTests(): array
    {
        if ($this->approved === null) {
            $this->approved = [];
            foreach (DB::table('lab_tests')->where('status', LabTests::STATUS_APPROVED)->orderBy('id')->get() as $row) {
                $this->approved[(int) $row->id] = LabTests::shape($row);
            }
        }

        return $this->approved;
    }

    private function configuredLanes(int $testId): array
    {
        if ($this->configuredLanes === null) {
            $this->configuredLanes = [];
            foreach (DB::table('lab_test_lanes')->get(['test_id', 'builder', 'model', 'runtime', 'reference']) as $lane) {
                $this->configuredLanes[(int) $lane->test_id][] = ['builder' => (string) $lane->builder,
                    'model' => $lane->model === null ? null : (string) $lane->model, 'runtime' => (string) $lane->runtime,
                    'reference' => $lane->reference === null ? null : (string) $lane->reference];
            }
        }

        return $this->configuredLanes[$testId] ?? [];
    }

    private function coverageIndex(array $revisions): CoverageIndex
    {
        $this->coverage ??= new CoverageIndex(app(PythonCoverageCorrections::class));
        $this->coverage->includeRevisions($revisions);

        return $this->coverage;
    }

    /**
     * Current revision followed by every explicit predecessor. Missing or
     * cyclic lineage refuses the gate rather than dropping its requirements.
     *
     * @return list<array<string,mixed>>
     */
    private function lineage(array $test): array
    {
        $rootId = (int) $test['id'];
        if (isset($this->lineages[$rootId])) {
            return $this->lineages[$rootId];
        }
        $revisions = [];
        $seen = [];
        while (true) {
            $id = (int) $test['id'];
            if (isset($seen[$id])) {
                throw new RuntimeException("Certification coverage has cyclic test lineage at test {$test['key']}.");
            }
            $seen[$id] = true;
            $revisions[] = $test;
            if ($test['supersedes_id'] === null) {
                return $this->lineages[$rootId] = $revisions;
            }
            $row = DB::table('lab_tests')->where('id', $test['supersedes_id'])->first();
            if ($row === null) {
                throw new RuntimeException("Certification coverage is missing predecessor {$test['supersedes_id']} for test {$test['key']}.");
            }
            $test = LabTests::shape($row);
        }
    }

    /** Every observed package, including the history of superseded revisions. */
    public function observedPackages(): array
    {
        $revisions = [];
        foreach ($this->approvedTests() as $test) {
            foreach ($this->lineage($test) as $revision) {
                $revisions[(int) $revision['id']] = $revision;
            }
        }

        return $this->coverageIndex($revisions)->observedPackages();
    }

    /** @param array{used:list<array<string,mixed>>} $lane */
    private static function usedAt(array $lane, string $package, string $commit): bool
    {
        foreach ($lane['used'] as $used) {
            if (($used['repo'] ?? null) === $package && is_string($used['ecosystem'] ?? null)
                && $used['ecosystem'] !== '' && strtolower((string) ($used['reference'] ?? '')) === $commit) {
                return true;
            }
        }

        return false;
    }

    /**
     * runsOf, keeping only the lanes that count toward this package
     * (JudgingPolicy::counts). A run left with no such lane is not a run of the
     * test for this package, so a later model-only rerun cannot hide (or stand
     * in for) the reference lanes of an earlier one.
     *
     * @return array<int, list<array{status:string, structural:?string, builder:string, runtime:string, used:list<array<string,mixed>>, failures:list<array<string,mixed>>|null}>>
     */
    private function runsFor(array $test, string $package): array
    {
        $runs = [];
        foreach ($this->runsOf($test, $package) as $runId => $lanes) {
            $counted = array_values(array_filter($lanes, static fn (array $l): bool => JudgingPolicy::counts($package, $l)));
            if ($counted !== []) {
                $runs[$runId] = $counted;
            }
        }

        return $runs;
    }

    /**
     * Settled, linked lanes of the test's current revision, grouped by run.
     * Only evaluate() reaches this verdict/report path; coverage planning uses
     * the compact index instead of retaining these arrays for every package.
     *
     * @return array<int, list<array{status:string, structural:?string, builder:string, runtime:string, used:list<array<string,mixed>>, failures:list<array<string,mixed>>|null}>>
     */
    private function runsOf(array $test, ?string $package = null): array
    {
        $cache = json_encode([$test['id'], $package], JSON_THROW_ON_ERROR);
        if (isset($this->runs[$cache])) {
            return $this->runs[$cache];
        }

        $rows = DB::table('lab_lanes')
            ->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_runs.test_id', $test['id'])
            ->where('lab_runs.digest', $test['digest'])
            ->whereNotNull('lab_lanes.test_lane_id')
            ->whereIn('lab_lanes.status', self::SETTLED)
            ->select('lab_lanes.id as lane_id', 'lab_lanes.run_id', 'lab_lanes.status', 'lab_lanes.structural_outcome', 'lab_lanes.semantic_outcome', 'lab_lanes.runtime', 'lab_lanes.builder', 'lab_lanes.model', 'lab_lanes.reference', 'lab_lanes.stack', 'lab_lanes.used', 'lab_lanes.report', 'lab_runs.lab')
            ->orderBy('lab_lanes.id')
            ->get();

        $runs = [];
        foreach ($rows as $row) {
            $stack = $row->stack === null ? [] : (json_decode((string) $row->stack, true) ?: []);
            $report = $row->report === null ? [] : (json_decode((string) $row->report, true) ?: []);
            $used = UsedPackages::ofLane($row->used === null ? null : json_decode((string) $row->used, true), $stack, (string) $row->builder);
            if ($package !== null) {
                $used = app(PythonCoverageCorrections::class)->apply($test, $row, $used, $package);
            }
            $runs[(int) $row->run_id][] = [
                // The lane's recorded failing checks (kit site lanes), or null
                // when the lane records none a known-red finding could be held to.
                'failures' => is_array($report['failures'] ?? null) ? array_values($report['failures']) : null,
                'status' => (string) $row->status,
                'structural' => $row->structural_outcome === null ? null : (string) $row->structural_outcome,
                'semantic' => $row->semantic_outcome === null ? null : (string) $row->semantic_outcome,
                // A specimen (a reference page with a planted defect) is scored
                // on what it caught (Specimens); null for every other lane.
                'specimen' => Specimens::planted((string) $row->lab, (string) $row->builder, $row->reference === null ? null : (string) $row->reference),
                'reference' => $row->reference === null ? null : (string) $row->reference,
                // The structural (error) check codes that fired, and the gates the reviewer hit.
                'errors' => array_values(array_map(static fn (array $c): string => (string) ($c['code'] ?? ''),
                    array_filter(is_array($report['checks'] ?? null) ? $report['checks'] : [], static fn ($c): bool => is_array($c) && ($c['severity'] ?? null) === 'error'))),
                'gates_hit' => array_values(array_filter((array) ($report['site']['gates_hit'] ?? []), 'is_string')),
                'builder' => (string) $row->builder,
                // Which model built it (JudgingPolicy excluded_models), null for a reference.
                'model' => $row->model === null ? null : (string) $row->model,
                'runtime' => (string) $row->runtime,
                'used' => $used,
            ];
        }

        return $this->runs[$cache] = $runs;
    }

    /** The lab's own commit: which instrument judged the runs. */
    public static function labCommit(): string
    {
        $source = new SourceGit(base_path());
        $result = Process::path($source->root())->env($source->environment())->run($source->command(['rev-parse', 'HEAD']));
        $sha = strtolower(trim($result->output()));

        if (! $result->successful() || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            throw new RuntimeException('Cannot read the lab\'s own commit (git rev-parse HEAD failed). A certificate must name the instrument that judged it.');
        }

        return $sha;
    }
}
