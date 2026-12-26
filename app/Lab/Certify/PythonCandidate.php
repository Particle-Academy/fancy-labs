<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use JsonException;
use RuntimeException;

/**
 * A Python package installed by `lab:install-candidate` into a virtualenv of its
 * own, as one run uses it: the interpreter to start a host with, and the proof
 * afterwards that the host executed THIS commit's code.
 */
final class PythonCandidate
{
    /** @param array<string,mixed> $entry */
    private function __construct(private readonly string $repo, private readonly array $entry) {}

    /** The candidate as it is now, or null when none is installed in an environment of its own. */
    public static function selected(string $repo, string $name): ?self
    {
        $entry = (new CandidateInstaller)->state()[$repo] ?? null;

        return is_array($entry) && ($entry['kind'] ?? null) === 'isolated-python' && ($entry['ecosystem'] ?? null) === 'pypi'
            && ($entry['name'] ?? null) === $name && preg_match('/^[0-9a-f]{40}$/', (string) ($entry['commit'] ?? '')) === 1
            ? new self($repo, $entry) : null;
    }

    /** Its interpreter. Throws when the environment is not, byte for byte, what was installed. */
    public function python(): string
    {
        return (new FixtureRuntime)->python($this->repo);
    }

    /**
     * What the hosts' measurements (lanes/python/behaviour_coverage.py) prove, one per
     * process. Every one must show this package's own functions running in judged
     * requests, from this environment, at this commit and version. Throws otherwise:
     * a run that cannot prove that credits nothing.
     *
     * @param  list<string>  $files
     * @return array{0: array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}, 1: array<string,mixed>} the credit, and the last report
     */
    public function proven(array $files): array
    {
        $credit = null;
        $report = null;
        foreach ($files as $file) {
            try {
                $report = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
            } catch (JsonException) {
                $report = null;
            }
            if (! is_array($report)) {
                throw new RuntimeException(basename($file)." is missing or unreadable, so nothing shows which {$this->repo} code the Python host ran.");
            }
            $environment = realpath((string) ($this->entry['path'] ?? '').'/venv');
            if ($environment === false || ! is_string($report['environment'] ?? null) || realpath($report['environment']) !== $environment) {
                throw new RuntimeException("The Python host did not run in the installed {$this->repo} environment.");
            }
            (new FixtureRuntime)->verifyPythonReport($this->repo, $report);
            $rows = array_values(array_filter(UsedPackages::fromPythonReport($report), fn (array $u): bool => $u['repo'] === $this->repo));
            if ($rows === []) {
                throw new RuntimeException("No request ran any {$this->repo} code (".basename($file).'), so the run measured nothing about it.');
            }
            if (count($rows) !== 1 || $rows[0]['reference'] !== $this->entry['commit'] || $rows[0]['version'] !== ($this->entry['version'] ?? null)) {
                throw new RuntimeException("The Python host ran {$this->repo} at ".($rows[0]['reference'] ?? 'no recorded commit').", not the installed {$this->entry['commit']}.");
            }
            $credit = $rows[0];
        }

        return [$credit ?? throw new RuntimeException('No measurement was given.'), $report];
    }
}
