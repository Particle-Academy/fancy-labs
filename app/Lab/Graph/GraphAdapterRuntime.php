<?php

declare(strict_types=1);

namespace App\Lab\Graph;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

/** Derive under GraphFixture's lock; never resolve or prune the parent's peers. */
final class GraphAdapterRuntime
{
    private const FORMAT = 1;

    private const CORE_FORMAT = 2;

    private const MARKER = '.graph-adapter.json';

    public function __construct(private readonly ?string $root = null) {}

    public function ensure(string $source, string $target, array $graph, ?array $peer, callable $build, ?array $core = null): array
    {
        $selections = $this->selections($peer, $core);
        if ($selections === []) {
            throw new RuntimeException('A private graph derivation needs a selected core or adapter.');
        }
        $peer = $selections[GraphAdapterCandidate::class] ?? null;
        $core = $selections[GraphCoreCandidate::class] ?? null;
        $names = array_column($selections, 'name');
        $files = [];
        foreach ($selections as $class => $entry) {
            $files[$class] = $class::files($entry);
        }
        $boundary = rtrim($this->root ?? GraphPackages::config()['root'], '/\\').'/fixture';
        $safe = new SafePaths($boundary);
        if ($safe->contained($source) === null || ! is_dir($source)
            || realpath(dirname($target)) !== realpath($boundary)
            || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/Di', basename($target)) !== 1) {
            throw new RuntimeException('The graph adapter runtime must stay within its own fixture directory.');
        }
        LabGc::touch($source);
        $before = $this->snapshot($source, $graph);
        if (file_exists($target) || is_link($target)) {
            if ($safe->contained($target) === null || SafePaths::isLink($target)) {
                throw new RuntimeException('The cached graph adapter fixture leaves its private directory.');
            }
            $info = $this->read($target, $graph, $peer, $before, $core);
            LabGc::touch($target);

            return $info + ['built_now' => false];
        }
        $temporary = $target.'.building';
        if (file_exists($temporary) || is_link($temporary)) {
            throw new RuntimeException('An unfinished graph adapter runtime remains; inspect it before retrying.');
        }
        $resolved = $this->resolved($source, $names);
        File::ensureDirectoryExists($temporary.'/runtime');
        $runtime = $temporary.'/runtime';
        $this->copy($source, $runtime, $source);
        foreach ($selections as $class => $entry) {
            $this->replace($runtime, $entry, $files[$class]);
        }
        if ($this->resolved($runtime, $names) !== $resolved) {
            throw new RuntimeException('A nonselected graph peer changed while deriving the adapter fixture.');
        }
        foreach ($selections as $class => $entry) {
            $class::verifyInstalled($runtime, $entry);
        }
        $timings = $build($runtime);
        if (! is_file($runtime.'/dist/index.html') || $this->resolved($runtime, $names) !== $resolved) {
            throw new RuntimeException('The graph adapter build omitted its output or changed a resolved peer.');
        }
        foreach ($selections as $class => $entry) {
            $class::verifyInstalled($runtime, $entry);
        }
        if ($this->snapshot($source, $graph) !== $before) {
            throw new RuntimeException('The retained graph fixture changed during adapter derivation.');
        }
        $lock = $this->jsonFile($runtime.'/package-lock.json');
        $info = ['key' => basename($target), 'candidate' => $graph,
            'adapter' => $this->adapterInfo($runtime, $peer),
            'candidates' => $this->candidates($graph, $peer, $core),
            'three' => $lock['packages']['node_modules/three']['version'] ?? null,
            'built_at' => now()->toIso8601String(), 'timings_s' => $timings];
        if ($core !== null) {
            $info['core'] = $this->peerInfo($core);
        }
        $marker = ['format' => $core === null ? self::FORMAT : self::CORE_FORMAT, 'source' => $before, 'graph' => $this->identity($graph),
            'peer' => GraphAdapterCandidate::fingerprint($peer), 'resolved_sha256' => $resolved,
            'runtime_sha256' => $this->snapshot($runtime, $graph)['sha256'], 'info' => $info];
        if ($core !== null) {
            $marker['core'] = GraphCoreCandidate::fingerprint($core);
        }
        if (File::put($temporary.'/'.self::MARKER, json_encode($marker, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false
            || ! rename($temporary, $target)) {
            throw new RuntimeException('Cannot publish the complete graph adapter fixture.');
        }

        return $this->read($target, $graph, $peer, $before, $core) + ['built_now' => true];
    }

    private function read(string $target, array $graph, ?array $peer, array $source, ?array $core = null): array
    {
        $file = $target.'/'.self::MARKER;
        $marker = is_file($file) ? $this->jsonFile($file) : null;
        $runtime = $target.'/runtime';
        $selections = $this->selections($peer, $core);
        if (! is_array($marker) || ($marker['format'] ?? null) !== ($core === null ? self::FORMAT : self::CORE_FORMAT) || ($marker['source'] ?? null) !== $source
            || ($marker['graph'] ?? null) !== $this->identity($graph)
            || ($marker['peer'] ?? null) !== GraphAdapterCandidate::fingerprint($peer)
            || ($marker['core'] ?? null) !== GraphCoreCandidate::fingerprint($core)
            || ($marker['resolved_sha256'] ?? null) !== $this->resolved($runtime, array_column($selections, 'name'))
            || ($marker['runtime_sha256'] ?? null) !== $this->snapshot($runtime, $graph)['sha256']) {
            throw new RuntimeException('The cached graph adapter fixture no longer holds its recorded identities and bytes.');
        }
        foreach ($selections as $class => $entry) {
            $class::verifyInstalled($runtime, $entry);
        }
        $info = $marker['info'] ?? null;
        $keys = ['key', 'candidate', 'adapter', 'candidates', 'three', 'built_at', 'timings_s', ...($core === null ? [] : ['core'])];
        if (! is_array($info) || array_diff(array_keys($info), $keys) !== [] || array_diff($keys, array_keys($info)) !== []
            || $info['key'] !== basename($target) || ! is_array($info['candidate'])
            || $this->identity($info['candidate']) !== $this->identity($graph)
            || $info['adapter'] !== $this->adapterInfo($runtime, $peer)
            || ($core !== null && ($info['core'] ?? null) !== $this->peerInfo($core))
            || $info['candidates'] !== $this->candidates($graph, $peer, $core)) {
            throw new RuntimeException('The cached graph adapter metadata differs from its verified execution and usage identities.');
        }

        return $info + ['dir' => $runtime];
    }

    /** @return array<class-string<GraphCandidate>,array<string,mixed>> */
    private function selections(?array $peer, ?array $core): array
    {
        $out = [];
        foreach ([GraphAdapterCandidate::class => $peer, GraphCoreCandidate::class => $core] as $class => $entry) {
            if ($entry !== null) {
                $out[$class] = $class::verify($entry);
            }
        }

        return $out;
    }

    private function candidates(array $graph, ?array $peer, ?array $core): array
    {
        return ['fancy-graph' => $graph + ['ecosystem' => 'npm']]
            + ($peer === null ? [] : [GraphAdapterCandidate::REPO => $peer])
            + ($core === null ? [] : [GraphCoreCandidate::REPO => $core]);
    }

    private function peerInfo(array $peer): array
    {
        return ['spec' => 'file:'.str_replace('\\', '/', $peer['tarball']), 'version' => $peer['version'], 'candidate' => $peer];
    }

    private function adapterInfo(string $runtime, ?array $peer): array
    {
        if ($peer !== null) {
            return $this->peerInfo($peer);
        }
        $package = $this->jsonFile($runtime.'/package.json');
        $installed = $this->jsonFile($runtime.'/node_modules/'.GraphAdapterCandidate::NAME.'/package.json');
        $spec = $package['dependencies'][GraphAdapterCandidate::NAME] ?? null;
        if (! is_string($spec) || ! is_string($installed['version'] ?? null)) {
            throw new RuntimeException('The retained graph fixture has no recorded published adapter.');
        }

        return ['spec' => $spec, 'version' => $installed['version']];
    }

    private function identity(array $graph): array
    {
        return ['name' => $graph['name'] ?? null, 'commit' => $graph['commit'] ?? null,
            'integrity' => $graph['integrity'] ?? null, 'version' => $graph['version'] ?? null];
    }

    private function snapshot(string $runtime, array $graph): array
    {
        return (new FixtureCandidateHistory(dirname($runtime)))->snapshot([
            'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $graph['name'],
            'commit' => $graph['commit'], 'path' => $runtime,
        ]);
    }

    private function copy(string $source, string $destination, string $boundary): void
    {
        $names = scandir($source);
        if ($names === false) {
            throw new RuntimeException('Cannot read a retained graph dependency.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $from = $source.'/'.$name;
            $to = $destination.'/'.$name;
            if (SafePaths::isLink($from, $source)) {
                $link = readlink($from);
                if (! is_link($from) || is_dir($from) || $link === false || preg_match('~^(?:[/\\\\]|[A-Za-z]:)~', $link)
                    || (new SafePaths($boundary))->contained((string) realpath($from)) === null || ! @symlink($link, $to)) {
                    throw new RuntimeException('A link prevents an exact private copy of the graph peers.');
                }
            } elseif (is_dir($from)) {
                File::ensureDirectoryExists($to);
                $this->copy($from, $to, $boundary);
            } elseif (! is_file($from) || ! copy($from, $to) || hash_file('sha256', $from) !== hash_file('sha256', $to)) {
                throw new RuntimeException('Cannot preserve a resolved graph dependency.');
            }
        }
    }

    private function replace(string $runtime, array $peer, array $files): void
    {
        $name = $peer['name'];
        $root = $runtime.'/node_modules/'.$name;
        if ((new SafePaths($runtime))->contained($root) === null || ! is_dir($root)) {
            throw new RuntimeException('The baseline has no contained graph adapter to replace.');
        }
        $safe = new SafePaths($root);
        foreach (scandir($root) ?: [] as $child) {
            if (in_array($child, ['.', '..', 'node_modules'], true)) {
                continue;
            }
            $path = $root.'/'.$child;
            $removed = is_link($path) && ! is_dir($path) ? unlink($path) : $safe->delete($path)['ok'];
            if (! $removed) {
                throw new RuntimeException('Cannot replace the private graph adapter files.');
            }
        }
        foreach ($files as $relative => $bytes) {
            $to = $root.'/'.$relative;
            File::ensureDirectoryExists(dirname($to));
            if ((dirname($to) !== $root && $safe->contained(dirname($to)) === null)
                || File::put($to, $bytes) === false || hash_file('sha256', $to) !== hash('sha256', $bytes)) {
                throw new RuntimeException('Cannot copy and verify the packed graph adapter bytes.');
            }
        }
        $manifest = json_decode($files['package.json'], true, flags: JSON_THROW_ON_ERROR);
        $spec = 'file:'.str_replace('\\', '/', $peer['tarball']);
        $package = $this->jsonFile($runtime.'/package.json');
        if (! isset($package['dependencies'][$name]) && $name !== GraphCoreCandidate::NAME) {
            throw new RuntimeException('The graph fixture has no explicit baseline adapter dependency.');
        }
        $package['dependencies'][$name] = $spec;
        File::put($runtime.'/package.json', json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = $this->jsonFile($runtime.'/'.$file);
            $key = 'node_modules/'.$name;
            if (! is_array($lock['packages'][$key] ?? null)) {
                throw new RuntimeException('The baseline npm ledger does not record the graph adapter.');
            }
            $lock['packages'][$key] = ['version' => $peer['version'], 'resolved' => $spec, 'integrity' => $peer['integrity']]
                + array_intersect_key($manifest, array_flip(['dependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta', 'engines', 'bin', 'license', 'os', 'cpu']))
                + array_intersect_key($lock['packages'][$key], array_flip(['dev', 'optional', 'devOptional', 'peer']));
            if (isset($lock['packages'][''])) {
                $lock['packages']['']['dependencies'][$name] = $spec;
            }
            if (File::put($runtime.'/'.$file, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Cannot record the graph adapter in its private npm ledger.');
            }
        }
    }

    /** Every nonselected installed byte and resolution, including nested/hidden peers. */
    private function resolved(string $runtime, array $names): string
    {
        $manifest = [];
        $selected = array_map(static fn (string $name): string => 'node_modules/'.$name, $names);
        $walk = function (string $path, string $relative) use (&$walk, &$manifest, $selected): void {
            foreach ($selected as $package) {
                if (str_starts_with($relative, $package.'/') && $relative !== $package.'/node_modules'
                    && ! str_starts_with($relative, $package.'/node_modules/')) {
                    return;
                }
            }
            if (SafePaths::isLink($path)) {
                if (! is_link($path) || is_dir($path) || ($link = readlink($path)) === false) {
                    throw new RuntimeException('A dependency directory link prevents private graph resolution.');
                }
                $manifest[$relative] = ['link', $link];
            } elseif (is_dir($path)) {
                $manifest[$relative] = ['directory'];
                $names = scandir($path);
                if ($names === false) {
                    throw new RuntimeException('Cannot fingerprint the resolved graph peers.');
                }
                foreach ($names as $name) {
                    if ($name !== '.' && $name !== '..') {
                        $walk($path.'/'.$name, ltrim($relative.'/'.$name, '/'));
                    }
                }
            } elseif (is_file($path)) {
                if (in_array($relative, ['package.json', 'package-lock.json', 'node_modules/.package-lock.json'], true)) {
                    $value = $this->jsonFile($path);
                    foreach ($selected as $package) {
                        $name = substr($package, strlen('node_modules/'));
                        unset($value['dependencies'][$name], $value['packages'][$package],
                            $value['packages']['']['dependencies'][$name]);
                    }
                    $manifest[$relative] = ['ledger', $value];
                } else {
                    $hash = hash_file('sha256', $path);
                    if ($hash === false) {
                        throw new RuntimeException('Cannot fingerprint a graph dependency file.');
                    }
                    $manifest[$relative] = ['file', $hash];
                }
            } else {
                throw new RuntimeException('An unreadable graph dependency prevents a private fixture.');
            }
        };
        foreach (['package.json', 'package-lock.json', 'node_modules'] as $name) {
            $walk($runtime.'/'.$name, $name);
        }
        ksort($manifest, SORT_STRING);

        return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function jsonFile(string $file): array
    {
        if (! is_file($file) || is_link($file)) {
            throw new RuntimeException('A graph fixture JSON record is missing or linked; reuse refused.');
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('A graph fixture JSON record is malformed; reuse refused.', previous: $error);
        }
        if (! is_array($value)) {
            throw new RuntimeException('A graph fixture JSON record is not an object; reuse refused.');
        }

        return $value;
    }
}
