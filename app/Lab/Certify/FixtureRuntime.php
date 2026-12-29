<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\LaravelJobs\JobBoardPeerRuntime;
use App\Lab\Sidecar\SidecarCandidates;
use RuntimeException;

/** Select retained fixture environments without changing the lab's shared dependencies. */
final class FixtureRuntime
{
    public function __construct(private readonly ?string $base = null) {}

    public function npmBase(string $repo): string
    {
        $entry = $this->isolated($repo, 'isolated-npm');

        $base = $entry === null ? ($this->base ?? base_path()) : $entry['path'].'/runtime';
        if ($repo === 'job-board') {
            $peer = ReactFancyCandidate::selected();
            $cores = SharedNpmCandidates::selected();
            if ($peer === null && $cores === []) {
                return $base;
            }
            if ($entry === null) {
                throw new RuntimeException('Install a retained job-board candidate before running its selected npm peers; shared-module fallback refused.');
            }

            return (new JobBoardPeerRuntime)->ensure($base, $entry, $peer, $cores);
        }

        return $base;
    }

    public function python(string $repo): string
    {
        $entry = $this->isolated($repo, 'isolated-python');

        return ProcessDocRuntime::venvPython($entry === null ? (string) config('lab.lanes.python_venv') : $entry['path'].'/venv');
    }

    /** @return list<string> */
    public function node(string $repo, string $script, array $args = []): array
    {
        $base = $this->npmBase($repo);
        $command = [(string) config('lab.lanes.node')];
        if ($base !== ($this->base ?? base_path())) {
            $command = [...$command, base_path('lanes/node/fixture-entry.mjs'), $base];
        }

        return [...$command, $script, ...$args];
    }

    public function verifyPythonReport(string $repo, ?array $report): void
    {
        $entry = $this->isolated($repo, 'isolated-python');
        if ($entry === null) {
            return;
        }
        if (($report['schema'] ?? null) === PythonBehaviourReport::SCHEMA
            && realpath((string) ($report['environment'] ?? '')) !== realpath($entry['path'].'/venv')) {
            throw new RuntimeException('Python execution was outside the selected fixture environment; candidate credit refused.');
        }
        $safe = new SafePaths($entry['path'].'/venv');
        foreach ((array) ($report['distributions'] ?? []) as $distribution) {
            if (! is_array($distribution) || strtolower(str_replace('_', '-', (string) ($distribution['name'] ?? ''))) !== $entry['name']) {
                continue;
            }
            $files = $distribution['files'] ?? (isset($distribution['file']) ? [$distribution['file']] : []);
            if (($distribution['commit'] ?? null) !== $entry['commit'] || ($distribution['version'] ?? null) !== $entry['version'] || ! is_array($files) || $files === []) {
                throw new RuntimeException('The Python fixture did not report the selected candidate and its loaded source files.');
            }
            foreach ($files as $file) {
                if (! is_string($file) || $safe->contained($file) === null) {
                    throw new RuntimeException('Python code loaded outside the selected fixture environment; candidate credit refused.');
                }
            }
        }
    }

    private function isolated(string $repo, string $kind): ?array
    {
        $entry = (new CandidateInstaller($this->base))->state()[$repo] ?? null;
        if ($entry !== null && LaneNpmPackages::find($repo) !== null && ($entry['kind'] ?? null) !== $kind) {
            throw new RuntimeException('This legacy Node candidate has no verified retained environment; shared fallback refused. Preserve its bytes and recover its baseline explicitly.');
        }
        if ($entry === null || ! str_starts_with((string) ($entry['kind'] ?? ''), 'isolated-')) {
            return null;
        }
        $history = new FixtureCandidateHistory((new SidecarCandidates($this->base))->root($repo), $this->base);
        if (($entry['kind'] ?? null) !== $kind || ($entry['artifact'] ?? null) !== $history->snapshot($entry)) {
            throw new RuntimeException('The isolated fixture environment no longer matches its recorded bytes; refused.');
        }

        return $entry;
    }
}
