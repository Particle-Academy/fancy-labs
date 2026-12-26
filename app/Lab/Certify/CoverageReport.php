<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/**
 * The `lab:certify --coverage` table, as data: every package the lab covers,
 * how, and by what. The command prints these rows and /records/certificates
 * draws them, from this one class, so the page cannot disagree with the CLI.
 *
 * Reads the database only; it never fetches. The caller hands in the set of
 * exempt package names, because where that comes from (a fresh fetch in the
 * CLI, the local clone on a page load) is the caller's decision.
 */
final class CoverageReport
{
    public function __construct(private readonly LabCertification $certification) {}

    /**
     * @param  array<string,mixed>  $exempt  keyed by package name
     * @return list<array{package:string, ecosystem:string, tests_using:int, tests_required:int, covered_because:string, benchmarks:string, judged:string, model_lanes:string}>
     */
    public function rows(array $exempt): array
    {
        // Every package anything covers: declared by lanes, declared by a
        // benchmark, or seen in the history/lineage of an approved test.
        $packages = array_fill_keys(array_keys(CertifiedPackages::all()), true);
        foreach ((new Benchmarks)->all() as $benchmark) {
            foreach ($benchmark['packages'] as $package) {
                $packages[$package] = true;
            }
        }

        foreach ($this->certification->observedPackages() as $package) {
            $packages[$package] = true;
        }

        ksort($packages);
        $rows = [];

        foreach (array_keys($packages) as $package) {
            $package = (string) $package;
            try {
                $plan = $this->certification->plan($package);
            } catch (PythonCorrectionRefusal $e) {
                $rows[] = ['package' => $package, 'ecosystem' => (string) (CertifiedPackages::find($package)['ecosystem'] ?? '?'), 'tests_using' => 0, 'tests_required' => 0,
                    'covered_because' => 'Plan unavailable: '.$e->getMessage(), 'benchmarks' => '',
                    'judged' => JudgingPolicy::label($package), 'model_lanes' => JudgingPolicy::modelLanesLabel($package)];

                continue;
            }
            if ($plan['tests'] === []) {
                $rows[] = ['package' => $package, 'ecosystem' => '-', 'tests_using' => 0, 'tests_required' => 0,
                    'covered_because' => isset($exempt[$package]) ? '(none: exempt, see below)' : '(none: the strict gate blocks it)', 'benchmarks' => '',
                    'judged' => JudgingPolicy::label($package), 'model_lanes' => JudgingPolicy::modelLanesLabel($package)];

                continue;
            }
            $uses = array_filter($plan['tests'], static fn (array $i): bool => $i['uses']);
            $why = array_unique(array_merge(...array_map(static fn (array $i): array => $i['why'], $uses)));
            $rows[] = ['package' => $package, 'ecosystem' => (string) (CertifiedPackages::find($package)['ecosystem'] ?? $plan['ecosystem'] ?? '?'),
                'tests_using' => count($uses), 'tests_required' => count($plan['tests']), 'covered_because' => implode('; ', $why),
                'benchmarks' => implode(', ', $plan['benchmarks']),
                // Which verdicts its lanes must pass (JudgingPolicy), with the ruling.
                'judged' => JudgingPolicy::label($package),
                // Whether model lanes count toward it at all (q_67be4e16 for fancy-cms),
                // and which model ids never do (q_f70eadc9 for charlotte).
                'model_lanes' => JudgingPolicy::modelLanesLabel($package)];
        }

        return $rows;
    }
}
