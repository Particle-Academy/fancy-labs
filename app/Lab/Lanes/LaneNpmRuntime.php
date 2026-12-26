<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\LaneNpmPackages;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use RuntimeException;
use Throwable;

/** Bind a process to one verified environment; a version probe reports identity, not execution. */
final class LaneNpmRuntime
{
    private readonly string $base;

    private readonly ?array $entry;

    private ?array $lastCall = null;

    public function __construct(private readonly string $repo)
    {
        $this->base = (new FixtureRuntime)->npmBase($repo);
        $this->entry = (new CandidateInstaller)->state()[$repo] ?? null;
    }

    public function call(string $script, array $args, string $what): array
    {
        $this->lastCall = null;
        $this->verify();
        $operation = match (true) {
            basename($script) === 'flow-runner.mjs' && ($args[0] ?? null) === 'run' => 'run',
            basename($script) === 'doc-writer.mjs' && ($args[1] ?? null) === 'write' => 'write',
            default => null,
        };
        $identity = $operation === null ? null : $this->identity();
        $flags = $this->entry === null ? [] : ['--flabs-strict-npm'];
        $command = (new FixtureRuntime)->node($this->repo, $script, [...$args, '--flabs-npm-base='.$this->base, ...$flags]);
        $answer = LaneProcess::json($what, $command, KitProcessEnv::make(storage_path('app/lanes/node-runtime.sqlite')));
        $this->verify();
        if ($identity !== null && $identity !== $this->identity()) {
            throw new RuntimeException('The Node root changed during its native operation; credit refused.');
        }
        $this->lastCall = $identity === null ? null : $identity + ['operation' => $operation];

        return $answer;
    }

    public function package(string $script, array $args, string $what): array
    {
        $answer = $this->call($script, $args, $what);
        $package = ['name' => (string) ($answer['name'] ?? ''), 'version' => isset($answer['version']) ? (string) $answer['version'] : null,
            'reference' => ProcessDocRuntime::commitOf($answer), 'provenance' => 'root-probe'];
        $identity = $this->identity();
        $root = $identity['root'];
        $file = $answer['loaded_file'] ?? null;
        $loaded = is_string($file) && str_starts_with($file, 'file://') ? rawurldecode(substr($file, 7)) : null;
        if (PHP_OS_FAMILY === 'Windows' && is_string($loaded) && preg_match('~^/[A-Za-z]:/~', $loaded) === 1) {
            $loaded = substr($loaded, 1);
        }
        if ($package['name'] !== $root['name'] || $package['version'] !== $root['version']
            || ! is_string($loaded) || (new SafePaths($this->base.'/node_modules/'.$root['name']))->contained($loaded) === null || ! is_file($loaded)) {
            throw new RuntimeException('The Node lane did not load the selected retained package and version; candidate credit refused.');
        }
        if ($this->entry !== null && ($root['reference'] ?? null) !== $this->entry['commit']) {
            throw new RuntimeException('The Node lane could not verify its retained candidate provenance.');
        }

        return array_replace($package, ['reference' => $root['reference'], 'used_packages' => [$root], 'root_binding' => $identity['binding'],
            'provenance' => $this->repo === 'fancy-flow' ? 'identity-only' : 'root-probe']);
    }

    /** A real graph call, after module setup, with evidence from its exact files. */
    public function runFlow(string $script, array $args, string $what): array
    {
        $identity = $this->identity();
        $attempt = $identity['root'] + ['provenance' => 'flow-attempt-unmeasured', 'used_packages' => [],
            'root_binding' => $identity['binding'], 'attempted_operation' => 'run'];
        try {
            $answer = $this->call($script, [...$args, '--flabs-measure-flow'], $what);
            if (is_string($answer['flow_measurement_error'] ?? null)) {
                throw new RuntimeException($answer['flow_measurement_error']);
            }
            if (is_array($answer['unsupported'] ?? null) && $answer['unsupported'] !== []) {
                return $answer + ['engine_evidence' => $attempt + ['measurement' => ['schema' => 'v8-functions-v2', 'state' => 'unsupported']]];
            }
            $measurement = $answer['flow_measurement'] ?? null;
            if (! is_array($measurement) || ($measurement['schema'] ?? null) !== 'v8-functions-v2' || ($measurement['phase'] ?? null) !== 'graph'
                || ! is_array($measurement['sources'] ?? null) || ! is_int($measurement['files'] ?? null) || $measurement['files'] < 1) {
                throw new RuntimeException('The Node Flow execution measurement is missing or invalid; candidate credit refused.');
            }
            $used = [];
            foreach ($measurement['sources'] as $source) {
                $path = is_array($source) ? ($source['path'] ?? null) : null;
                $packageRoot = is_array($source) ? ($source['package_root'] ?? null) : null;
                $name = is_array($source) ? ($source['package'] ?? null) : null;
                if (! is_string($name) || ! is_string($path) || ! is_string($packageRoot)
                    || (new SafePaths($this->base.'/node_modules'))->contained($path) === null
                    || (new SafePaths($packageRoot))->contained($path) === null || ! is_file($path)
                    || ($source['sha256'] ?? null) !== hash_file('sha256', $path)) {
                    throw new RuntimeException('The measured Node Flow source escaped its retained environment or changed.');
                }
                $modules = (new SafePaths($this->base.'/node_modules'))->root();
                $physicalRoot = str_replace('\\', '/', (string) realpath($packageRoot));
                if ($modules === null || ! str_starts_with(strtolower($physicalRoot), strtolower($modules).'/')) {
                    throw new RuntimeException('The measured Node Flow package root escaped its retained environment.');
                }
                $location = 'node_modules/'.substr($physicalRoot, strlen($modules) + 1);
                $entries = UsedPackages::fromLabNpmAt($this->base, [$name], $this->entry === null ? [] : [$this->repo => $this->entry], [$name => $location]);
                if (count($entries) !== 1) {
                    throw new RuntimeException('A measured Flow source has no locked package identity.');
                }
                $entry = $entries[0];
                if (isset($used[$name]) && $used[$name] !== $entry) {
                    throw new RuntimeException('Two executed copies of a Flow package have different identities; candidate credit refused.');
                }
                $used[$name] = $entry;
            }
            ksort($used);
            $root = $used[$identity['root']['name']] ?? null;
            $this->verify();
            if ($identity !== $this->identity() || $root !== $identity['root']) {
                throw new RuntimeException('The Node Flow graph did not execute the selected retained package and version, or its binding changed.');
            }
            unset($answer['flow_measurement'], $answer['flow_measurement_error']);
            NodeRootOperations::current()?->recordFlow($identity['binding'], $root, array_values($used));

            return $answer + ['engine_evidence' => $root + ['provenance' => 'flow-v8-executed', 'root_binding' => $identity['binding'],
                'used_packages' => array_values($used), 'measurement' => $measurement]];
        } catch (Throwable $error) {
            throw new FlowMeasurementFault($error->getMessage(), $attempt, $error);
        }
    }

    /** Called only after the runtime validates a real native operation's result. */
    public function completed(string $operation): void
    {
        if ($this->lastCall === null || $this->lastCall['operation'] !== $operation) {
            throw new RuntimeException('A Node version probe is not a completed run or write.');
        }
        $this->verify();
        $identity = $this->identity();
        if ($identity['binding'] !== $this->lastCall['binding'] || $identity['root'] !== $this->lastCall['root']) {
            throw new RuntimeException('The completed Node operation no longer matches its verified root.');
        }
        NodeRootOperations::current()?->record($identity['binding'], $identity['root'], $operation);
        $this->lastCall = null;
    }

    private function identity(): array
    {
        $name = LaneNpmPackages::find($this->repo)['name'] ?? throw new RuntimeException('Unknown Node engine/writer root.');
        $roots = UsedPackages::fromLabNpm($this->base, [$name], $this->entry === null ? [] : [$this->repo => $this->entry]);
        if (count($roots) !== 1 || $roots[0]['repo'] !== $this->repo) {
            throw new RuntimeException('Cannot verify the native Node root.');
        }
        $binding = hash('sha256', json_encode(['base' => realpath($this->base), 'root' => $roots[0],
            'manifest' => hash_file('sha256', $this->base.'/node_modules/'.$name.'/package.json'),
            'artifact' => $this->entry['artifact'] ?? null, 'integrity' => $this->entry['integrity'] ?? null], JSON_THROW_ON_ERROR));

        return ['root' => $roots[0], 'binding' => $binding];
    }

    private function verify(): void
    {
        $current = (new CandidateInstaller)->state()[$this->repo] ?? null;
        if ($current !== $this->entry || (new FixtureRuntime)->npmBase($this->repo) !== $this->base) {
            throw new RuntimeException('The selected Node candidate changed during measurement; refused.');
        }
    }
}
