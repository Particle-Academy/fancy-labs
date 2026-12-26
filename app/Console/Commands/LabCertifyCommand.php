<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\LabExemption;
use App\Lab\Certify\PythonCorrectionRefusal;
use App\Lab\Certify\PythonCoverageCorrections;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Issue and PUBLISH a signed lab-run certificate for one release of one package.
 *
 * The release gates (`pre-push-tag-guard.sh` and each `publish.yml`) refuse a
 * tag whose certificate is missing from Particle-Academy/lab-certificates or
 * does not verify. So: install the candidate (`lab:install-candidate`), run the
 * benchmarks that cover the package with `lab:run`, then certify that commit.
 *
 * Refusals name everything missing at once -- "no lab suite", "test X never run
 * on <commit>", "test X failed" -- and nothing is signed or pushed. A push that
 * fails refuses too: a certificate the gates cannot fetch was not issued.
 *
 * `--coverage` lists every package the lab covers, how, and by what.
 */
final class LabCertifyCommand extends Command
{
    protected $signature = 'lab:certify
        {package? : The package REPO name, e.g. holy-sheet or holy-sheet-js}
        {version? : The version being released, without a leading v}
        {commit? : The full 40-character commit the tag will point at}
        {--replace : Replace a published certificate for this version that names another commit}
        {--plan : Explain requirements and evaluate without signing, fetching, or publishing}
        {--json : Emit machine-readable output; requires --plan or --coverage-health}
        {--coverage-health : Check correction evidence read-only, without certifying or fetching}
        {--coverage : List each package the lab covers, and by which tests and benchmarks}';

    protected $description = 'Sign and publish a certificate that a package release passed its lab benchmarks on an exact commit.';

    public function handle(LabCertification $certification): int
    {
        if (($this->option('json') && ! $this->option('plan') && ! $this->option('coverage-health'))
            || ($this->option('coverage-health') && ($this->option('plan') || $this->option('coverage') || $this->option('replace')))
            || ($this->option('plan') && ($this->option('coverage') || $this->option('replace')))) {
            $this->error($this->option('coverage-health')
                ? '--coverage-health cannot be combined with --plan, --coverage or --replace.'
                : '--json requires --plan; --plan cannot be combined with --coverage or --replace.');

            return self::FAILURE;
        }
        if ($this->option('coverage-health')) {
            return $this->coverageHealth();
        }
        if ($this->option('coverage')) {
            return $this->coverage($certification);
        }

        $package = (string) $this->argument('package');
        $version = (string) $this->argument('version');
        $commit = (string) $this->argument('commit');

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $package) !== 1) {
            $this->error('The package must be a repo name such as holy-sheet-js.');

            return self::FAILURE;
        }

        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            $this->error("The version must be a release version without a leading v, e.g. 2.11.0 (got '{$version}').");

            return self::FAILURE;
        }

        if (preg_match('/^[0-9a-fA-F]{40}$/', $commit) !== 1) {
            $this->error('The commit must be the full 40-character SHA the tag will point at (git rev-parse HEAD), not an abbreviation.');

            return self::FAILURE;
        }

        try {
            if ($this->option('plan')) {
                return $this->inspection($certification, $package, $version, strtolower($commit));
            }
            // Load the key BEFORE judging, so a missing key is never discovered
            // after a person has read "all tests pass" and moved on.
            $this->correctionWarnings();
            $signer = CertificateSigner::fromConfig();
            $result = $certification->evaluate($package, $version, $commit);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($result['certificate'] === null) {
            $this->line('');
            $this->line("  <fg=red;options=bold>REFUSED</> no certificate for {$package} {$version} at ".strtolower($commit).'.');
            $this->line('');

            foreach ($result['refusals'] as $refusal) {
                $this->line('  - '.$refusal);
            }

            $this->line('');
            $this->line('  Install the candidate (<options=bold>php artisan lab:install-candidate '.$package.' <commit></>), run the');
            $this->line('  missing tests with <options=bold>php artisan lab:run</>, then certify again.');
            $this->line('  Strict (owner, 2026-11-10): a package no benchmark covers gets no release.');
            $this->line('');

            return self::FAILURE;
        }

        $signed = $signer->sign($result['certificate']);
        // Written in canonical key order, pretty-printed. The signature is over
        // the canonical bytes, so the layout here is for people only.
        $json = json_encode(
            json_decode(CertificateSigner::canonical($signed), true, 512, JSON_THROW_ON_ERROR),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        try {
            $path = CertificatePublisher::fromConfig()->publish($signed, $json, (bool) $this->option('replace'));
        } catch (RuntimeException $e) {
            $this->line('');
            $this->line("  <fg=red;options=bold>REFUSED</> {$package} {$version} passed, but the certificate was not published.");
            $this->line('  '.str_replace("\n", "\n  ", $e->getMessage()));
            $this->line('');

            return self::FAILURE;
        }

        $this->line('');
        $this->line("  <fg=green;options=bold>CERTIFIED</> {$package} {$version} at {$signed['commit']}");
        $this->line('  tests: '.count($signed['tests']).'   benchmarks: '.(implode(', ', $signed['benchmarks']) ?: '(none)')
            .'   paid runs: '.$signed['paid_runs'].'   lab: '.$signed['lab_commit']);
        $this->line('  judged: '.$signed['judged'].'   model lanes: '.($signed['model_lanes'] ?? 'counted')
            .(isset($signed['judged_rulings']) ? '   (owner rulings '.implode(', ', $signed['judged_rulings']).')' : ''));
        $this->line('  published: Particle-Academy/lab-certificates '.$package.'/'.$version.'.json');
        $this->line('  local clone: '.$path);
        $this->line('');

        return self::SUCCESS;
    }

    /** Read-only inspection: never instantiate a signer or publisher. */
    private function inspection(LabCertification $certification, string $package, string $version, string $commit): int
    {
        try {
            $plan = $certification->plan($package);
            $result = $certification->evaluate($package, $version, $commit);
        } catch (PythonCorrectionRefusal $e) {
            $plan = ['tests' => [], 'benchmarks' => [], 'retired' => []];
            $result = ['certificate' => null, 'refusals' => [$e->getMessage()]];
        }
        $candidates = new BenchmarkCandidates;
        $requirements = array_map(static fn (array $item): array => [
            'test' => $item['test']['key'], 'title' => $item['test']['title'],
            'uses' => $item['uses'], 'why' => $item['why'], 'benchmarks' => $item['benchmarks'],
            'applicability' => $item['applicability'],
            'candidates' => $candidates->assess($item['test']),
        ], $plan['tests']);
        // Separate from `satisfied`: that is whether recorded runs earn a
        // certificate, this is whether a NEW run could start right now.
        $preflight = $candidates->preflight(array_map(static fn (array $item): array => ['test' => $item['test'], 'lanes' => null], $plan['tests']));
        // Zero tests checked is not "ready": there is nothing a run could cover.
        $preflight['ready'] = $preflight['ready'] && $plan['tests'] !== [];
        $satisfied = $result['certificate'] !== null;
        if ($this->option('json')) {
            $this->line(json_encode([
                'mode' => 'plan', 'package' => $package, 'version' => $version, 'commit' => $commit,
                'satisfied' => $satisfied, 'run_preflight' => $preflight, 'benchmarks' => $plan['benchmarks'],
                'requirements' => $requirements, 'refusals' => $result['refusals'],
                'retired_coverage' => $plan['retired'],
                'python_corrections' => app(PythonCoverageCorrections::class)->records($package),
                'python_canonical_bindings' => app(PythonCoverageCorrections::class)->bindings($package),
                'python_correction_health' => app(PythonCoverageCorrections::class)->health(),
                'signed' => false, 'published' => false,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->line("PLAN {$package} {$version} at {$commit}");
            $this->correctionWarnings();
            $this->corrections($package);
            $this->table(['test', 'title', 'uses package', 'coverage', 'benchmarks'], array_map(static fn (array $r): array => [
                $r['test'], $r['title'], $r['uses'] ? 'yes' : 'whole benchmark', implode('; ', $r['why']), implode(', ', $r['benchmarks']),
            ], $requirements));
            foreach ($plan['retired'] as $retired) {
                $this->line("  retired: {$retired['test']} no longer covers {$package} (was {$retired['from']}); {$retired['replacement']} does. Rulings: ".implode('; ', $retired['rulings']));
            }
            $this->candidateRequirements($requirements, $preflight);
            foreach ($result['refusals'] as $refusal) {
                $this->line('  - '.$refusal);
            }
            $this->line($satisfied ? 'Requirements satisfied. Nothing signed or published.' : 'Requirements not satisfied. Nothing signed or published.');
        }

        return $satisfied ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One line per test and candidate, so a long repo list is never cut by a table.
     *
     * @param  list<array<string,mixed>>  $requirements
     * @param  array{ready:bool, missing:list<string>, install:list<string>, undetermined:list<string>}  $preflight
     */
    private function candidateRequirements(array $requirements, array $preflight): void
    {
        if ($requirements === []) {
            $this->line('No required tests, so there is no run whose candidates could be checked.');

            return;
        }

        $this->line('Required candidates per test:');
        foreach ($requirements as $requirement) {
            $assessment = $requirement['candidates'];
            if (! $assessment['determined']) {
                $this->line("  {$requirement['test']}: CANNOT BE DETERMINED: ".OutputFormatter::escape((string) $assessment['problem']));

                continue;
            }
            if ($assessment['required'] === []) {
                $this->line("  {$requirement['test']}: none");

                continue;
            }
            $this->line("  {$requirement['test']}:");
            foreach ($assessment['required'] as $candidate) {
                $this->line("    {$candidate['repo']}: ".($candidate['installed'] ? 'installed' : 'MISSING'));
            }
        }

        if ($preflight['ready']) {
            $this->line('A new lab:run can start: every required candidate is installed.');

            return;
        }
        $this->line('A new lab:run would be REFUSED before it started:');
        foreach ($preflight['install'] as $command) {
            $this->line('  '.OutputFormatter::escape($command));
        }
        foreach ($preflight['undetermined'] as $problem) {
            $this->line('  cannot be determined for '.OutputFormatter::escape($problem));
        }
    }

    private function coverage(LabCertification $certification): int
    {
        $exempt = $this->exemptions();
        // The same rows /records/certificates draws (CoverageReport), so the
        // page and this table cannot disagree.
        $rows = array_map('array_values', (new CoverageReport($certification))->rows($exempt));

        $this->table(['package', 'ecosystem', 'tests using it', 'tests required', 'covered because', 'benchmarks', 'judged', 'model lanes'], $rows);
        $this->corrections();
        $this->correctionWarnings();
        $this->line('  Every package not listed has no lab suite, and the strict gate blocks its releases.');
        $this->line('  judged: which verdicts a covering lane must pass. full = structural and semantic; structural = the structural');
        $this->line('  outcome alone, by the owner rulings named (JudgingPolicy).');
        $this->line('  model lanes: counted = paid model lanes cover the package like any other; excluded = they never count toward it,');
        $this->line('  neither as coverage nor as a requirement, and only reference and kit lanes judge it.');

        $this->line('');
        $this->line('  <options=bold>Exempt from the lab gate (lab:exempt)</>: these release without a certificate. The lab gate only;');
        $this->line('  they stay in every drift watcher. A certificate that exists for a release is still checked.');
        if ($exempt === []) {
            $this->line('  (none)');
        } else {
            $this->table(['package', 'reason', 'issued', 'lab'], array_map(
                static fn (array $e): array => [$e['package'], $e['reason'], $e['issued_at'], substr((string) $e['lab_commit'], 0, 12)],
                array_values($exempt),
            ));
        }

        return self::SUCCESS;
    }

    private function corrections(?string $package = null): void
    {
        $records = app(PythonCoverageCorrections::class)->records($package);
        if ($records !== []) {
            $this->line('Reviewed legacy Python observation corrections (raw runs and artifacts retained):');
            $this->table(['event', 'package', 'test/revision', 'run/lane', 'reason', 'approval'], array_map(static fn (array $r): array => [
                $r['id'], $r['package']['repo'], $r['test_id'].'/'.$r['revision'], $r['run_id'].'/'.$r['lane_id'], $r['reason'], $r['approval']['message_id'],
            ], $records));
        }
        $bindings = app(PythonCoverageCorrections::class)->bindings($package);
        if ($bindings !== []) {
            $this->line('Canonical JSON bindings (separately approved; original events retained):');
            $this->table(['event', 'schema', 'report SHA256', 'used SHA256', 'approval'], array_map(static fn (array $b): array => [
                $b['event_id'], $b['schema'], $b['report_sha256'], $b['used_sha256'], $b['approval']['message_id'],
            ], $bindings));
        }
    }

    private function correctionWarnings(): void
    {
        foreach (app(PythonCoverageCorrections::class)->health()['events'] as $event) {
            if (! $event['ok']) {
                $this->warn('Python correction health: '.$event['problem'].' Only its consuming package is blocked.');
            }
        }
    }

    private function coverageHealth(): int
    {
        $health = app(PythonCoverageCorrections::class)->health();
        if ($this->option('json')) {
            $this->line(json_encode($health + ['signed' => false, 'published' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } elseif ($health['ok']) {
            $this->line('Python correction evidence is healthy. Nothing signed, published or fetched.');
        } else {
            $this->correctionWarnings();
        }

        return $health['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Standing exemptions, as lab-certificates holds them. Each is verified
     * against the lab key; a forged, revoked or malformed one is not listed.
     *
     * @return array<string,array<string,mixed>>
     */
    private function exemptions(): array
    {
        try {
            $dir = CertificatePublisher::fromConfig()->refresh();
        } catch (RuntimeException $e) {
            $dir = (string) config('lab.certify.path');
            $this->warn('  Could not refresh lab-certificates ('.$e->getMessage().'); exemptions below are from the local clone and may be stale.');
        }

        try {
            return LabExemption::standing($dir, LabExemption::keys());
        } catch (RuntimeException $e) {
            $this->warn('  Cannot list exemptions: '.$e->getMessage());

            return [];
        }
    }
}
