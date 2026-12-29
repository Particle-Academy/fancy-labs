<?php

declare(strict_types=1);

namespace App\Lab\LaravelJobs;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\Certify\SharedNpmCandidates;
use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** A derived client fixture; the installed job-board candidate stays immutable. */
final class JobBoardPeerRuntime
{
    private const MARKER = '.peer-runtime.json';

    private const FORMAT = 3;

    public function ensure(string $source, array $entry, ?array $peer, array $cores = []): string
    {
        $root = rtrim((string) config('lab.laravel_jobs.root'), '/\\');
        $history = new FixtureCandidateHistory($root.'/candidates');
        $before = $history->snapshot($entry);
        if (($entry['kind'] ?? null) !== 'isolated-npm' || ($entry['artifact'] ?? null) !== $before
            || realpath($source) !== realpath($entry['path'].'/runtime')) {
            throw new RuntimeException('The job-board peer fixture requires its verified retained npm candidate; no shared installation was changed.');
        }
        $key = substr(hash('sha256', json_encode(['format' => self::FORMAT, 'source' => $before, 'peer' => ReactFancyCandidate::fingerprint($peer),
            'shared_npm_candidates' => SharedNpmCandidates::fingerprint($cores)], JSON_THROW_ON_ERROR)), 0, 20);
        File::ensureDirectoryExists($root.'/fixture');
        $lock = fopen($root.'/peer-runtime.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the job-board peer fixture.');
        }
        try {
            $dir = $root.'/fixture/'.$key;
            if (is_dir($dir)) {
                $saved = self::selection($dir.'/runtime');
                if (ReactFancyCandidate::fingerprint($saved['peer']) !== ReactFancyCandidate::fingerprint($peer)
                    || SharedNpmCandidates::fingerprint($saved['cores']) !== SharedNpmCandidates::fingerprint($cores)) {
                    throw new RuntimeException('The cached job-board fixture does not record the selected peer.');
                }
                LabGc::touch($dir);

                return $dir.'/runtime';
            }
            $tmp = $dir.'.building';
            if (file_exists($tmp)) {
                throw new RuntimeException('An unfinished job-board peer fixture remains; inspect it before retrying.');
            }
            File::ensureDirectoryExists($tmp.'/runtime');
            $excluded = self::excluded($source, $peer, $cores);
            $resolved = self::resolved($source, $excluded);
            $this->copy($source, $tmp.'/runtime', $source);
            if ($peer !== null) {
                $this->replacePeer($tmp.'/runtime', $peer);
            }
            foreach ($cores as $core) {
                SharedNpmCandidates::replace($tmp.'/runtime', $core);
            }
            if (self::resolved($tmp.'/runtime', $excluded) !== $resolved) {
                throw new RuntimeException('A nonselected resolved job-board dependency changed; peer fixture refused.');
            }
            if ($peer !== null) {
                ReactFancyCandidate::verifyInstalled($tmp.'/runtime', $peer);
            }
            SharedNpmCandidates::verifySelection($tmp.'/runtime', $cores);
            $runtimeEntry = ['name' => $entry['name'], 'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'commit' => $entry['commit'], 'path' => $tmp.'/runtime'];
            $runtime = (new FixtureCandidateHistory($tmp))->snapshot($runtimeEntry);
            if ($history->snapshot($entry) !== $before) {
                throw new RuntimeException('The retained job-board runtime changed during fixture preparation; candidate credit refused.');
            }
            File::put($tmp.'/'.self::MARKER, json_encode(['format' => self::FORMAT, 'peer' => $peer, 'cores' => $cores, 'source' => $before, 'resolved_sha256' => $resolved, 'runtime_sha256' => $runtime['sha256'],
                'job_board' => $entry, 'built_at' => now()->toIso8601String()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! rename($tmp, $dir)) {
                throw new RuntimeException('Could not publish the completed job-board peer fixture.');
            }
            self::peer($dir.'/runtime');

            return $dir.'/runtime';
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function peer(string $base): ?array
    {
        return self::selection($base)['peer'];
    }

    public static function selection(string $base): array
    {
        $file = dirname($base).'/'.self::MARKER;
        if (! is_file($file)) {
            return ['peer' => null, 'cores' => []];
        }
        $info = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (($info['format'] ?? null) !== self::FORMAT || self::resolved($base, self::excluded($base, $info['peer'] ?? null, $info['cores'] ?? [])) !== ($info['resolved_sha256'] ?? null)) {
            throw new RuntimeException('The job-board peer fixture does not preserve its resolved dependency graph.');
        }
        $entry = ['name' => '@particle-academy/job-board', 'ecosystem' => 'npm', 'kind' => 'isolated-npm',
            'commit' => $info['job_board']['commit'], 'path' => $base];
        $actual = (new FixtureCandidateHistory(dirname($base)))->snapshot($entry);
        if ($actual['sha256'] !== ($info['runtime_sha256'] ?? null)) {
            throw new RuntimeException('The job-board peer fixture no longer holds its recorded installed bytes.');
        }
        if (($info['peer'] ?? null) !== null) {
            ReactFancyCandidate::verifyInstalled($base, $info['peer']);
        }
        foreach ($info['cores'] ?? [] as $core) {
            SharedNpmCandidates::verifyInstalled($base, $core);
        }

        return ['peer' => $info['peer'] ?? null, 'cores' => $info['cores'] ?? []];
    }

    private static function excluded(string $base, ?array $peer, array $cores): array
    {
        return [...($peer === null ? [] : ['node_modules/'.ReactFancyCandidate::NAME]), ...SharedNpmCandidates::paths($base, $cores)];
    }

    private function copy(string $source, string $destination, string $boundary): void
    {
        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $source.'/'.$name;
            $next = $destination.'/'.$name;
            if (SafePaths::isLink($path, $source)) {
                $target = readlink($path);
                if (! is_link($path) || $target === false || is_dir($path) || preg_match('~^(?:[/\\\\]|[A-Za-z]:)~', $target)
                    || (new SafePaths($boundary))->contained((string) realpath($path)) === null || ! symlink($target, $next)) {
                    throw new RuntimeException('A link in the retained job-board runtime prevents a safe private fixture.');
                }
            } elseif (is_dir($path)) {
                File::ensureDirectoryExists($next);
                $this->copy($path, $next, $boundary);
            } elseif (! is_file($path) || ! copy($path, $next) || hash_file('sha256', $path) !== hash_file('sha256', $next)) {
                throw new RuntimeException('Could not preserve a job-board dependency while preparing the private fixture.');
            }
        }
    }

    /** Copy packed files, without asking npm to resolve or prune the retained graph. */
    private function replacePeer(string $runtime, array $peer): void
    {
        $peer = ReactFancyCandidate::verify($peer);
        $archive = new PharData($peer['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $name = str_replace('\\', '/', $file->getPathname());
            $relative = str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : '';
            $parts = explode('/', $relative);
            if (! $file->isFile() || $file->isLink() || $relative === '' || in_array('', $parts, true) || in_array('.', $parts, true)
                || in_array('..', $parts, true) || preg_match('~[:\x00-\x1f]~', $relative) || $parts[0] === 'node_modules') {
                throw new RuntimeException('Unsupported packed react-fancy entry; replacing other resolved packages is refused.');
            }
            $files[$relative] = $file;
        }
        $root = $runtime.'/node_modules/'.ReactFancyCandidate::NAME;
        if ((new SafePaths($runtime))->contained($root) === null || ! is_dir($root)) {
            throw new RuntimeException('The retained react-fancy package is outside its private runtime.');
        }
        $safe = new SafePaths($root);
        foreach (scandir($root) ?: [] as $name) {
            if (in_array($name, ['.', '..', 'node_modules'], true)) {
                continue;
            }
            $path = $root.'/'.$name;
            $removed = is_link($path) && ! is_dir($path) ? unlink($path) : $safe->delete($path)['ok'];
            if (! $removed) {
                throw new RuntimeException('Cannot replace the packed peer files within the private runtime.');
            }
        }
        foreach ($files as $relative => $file) {
            $destination = $root.'/'.$relative;
            File::ensureDirectoryExists(dirname($destination));
            if ((dirname($destination) !== $root && $safe->contained(dirname($destination)) === null) || File::put($destination, $file->getContent()) === false
                || hash_file('sha256', $destination) !== hash('sha256', $file->getContent())) {
                throw new RuntimeException('Could not copy and verify the packed react-fancy bytes.');
            }
        }
        $manifest = json_decode($archive['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode((string) file_get_contents($runtime.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $key = 'node_modules/'.ReactFancyCandidate::NAME;
            if (! is_array($lock['packages'][$key] ?? null)) {
                throw new RuntimeException('The retained npm ledger has no resolved react-fancy package.');
            }
            $lock['packages'][$key] = ['version' => $peer['version'], 'resolved' => 'file:'.str_replace('\\', '/', $peer['tarball']), 'integrity' => $peer['integrity']]
                + array_intersect_key($manifest, array_flip(['dependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta', 'engines', 'bin', 'license', 'os', 'cpu']))
                + array_intersect_key($lock['packages'][$key], array_flip(['dev', 'optional', 'devOptional', 'peer']));
            if (File::put($runtime.'/'.$file, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Cannot record the packed peer in its private npm ledger.');
            }
        }
    }

    /** All nonselected files and resolution records, including nested and hidden dependencies. */
    private static function resolved(string $runtime, array $selected): string
    {
        $manifest = [];
        $walk = function (string $path, string $relative) use (&$walk, &$manifest, $selected): void {
            foreach ($selected as $root) {
                if ($relative === $root) {
                    if (is_dir($path.'/node_modules')) {
                        $walk($path.'/node_modules', $relative.'/node_modules');
                    }

                    return;
                }
            }
            if (SafePaths::isLink($path)) {
                if (! is_link($path) || is_dir($path) || ($target = readlink($path)) === false) {
                    throw new RuntimeException('A dependency directory link prevents a private resolved graph.');
                }
                $manifest[$relative] = ['link', $target];
            } elseif (is_dir($path)) {
                $manifest[$relative] = ['directory'];
                $names = scandir($path);
                if ($names === false) {
                    throw new RuntimeException('Cannot read the retained dependency graph.');
                }
                foreach ($names as $name) {
                    if ($name !== '.' && $name !== '..') {
                        $walk($path.'/'.$name, ltrim($relative.'/'.$name, '/'));
                    }
                }
            } elseif (is_file($path)) {
                if (in_array($relative, ['package-lock.json', 'node_modules/.package-lock.json'], true)) {
                    $lock = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                    foreach ($selected as $root) {
                        unset($lock['packages'][$root]);
                    }
                    $manifest[$relative] = ['ledger', $lock];
                } else {
                    $hash = hash_file('sha256', $path);
                    if ($hash === false) {
                        throw new RuntimeException('Cannot fingerprint a resolved dependency.');
                    }
                    $manifest[$relative] = ['file', $hash];
                }
            } else {
                throw new RuntimeException('An unreadable dependency prevents a private resolved graph.');
            }
        };
        $walk($runtime, '');
        ksort($manifest, SORT_STRING);

        return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
