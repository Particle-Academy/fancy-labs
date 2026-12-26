<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Sidecar\SidecarCandidates;
use PharData;
use RuntimeException;

/**
 * Proves the package files a runtime LOADED are the candidate commit's files.
 *
 * The install already recorded what the candidate is (a source tree, or a
 * tarball and its integrity), and the project records what it installed. Neither
 * says what ran: a file edited inside vendor/ or node_modules/ keeps both
 * records true. So every loaded file is hashed and compared with the same file
 * in the candidate's own tree or tarball, after the run.
 *
 * Python's equivalent is in lanes/python/behaviour_coverage.py (each executed
 * source against its distribution's RECORD) and FixtureRuntime.
 *
 * Throws on the first thing it cannot prove. A run whose code is not proven
 * credits nothing.
 */
final class TwinProvenance
{
    /**
     * @param  array<string,mixed>|null  $candidate  TwinPackages::candidate(), or null for a released original
     * @param  list<string>  $loaded  absolute paths of the files the process loaded
     * @return array<string,string> each loaded package file, relative to its package, and its sha256
     */
    public static function verify(string $project, string $name, string $runtime, ?array $candidate, array $loaded): array
    {
        $clean = static fn (string $path): string => str_replace('\\', '/', $path);
        $root = realpath($project.($runtime === 'php' ? '/vendor/' : '/node_modules/').$name);
        if ($root === false) {
            throw new RuntimeException("{$name} is not installed in the {$runtime} project.");
        }
        $prefix = $clean($root).'/';
        $files = [];
        foreach ($loaded as $path) {
            $real = realpath($path);
            $seen = $clean($real === false ? $path : $real);
            if (stripos($seen, $prefix) !== 0) {
                if (stripos($seen, '/'.$name.'/') !== false) {
                    throw new RuntimeException("{$name} loaded from outside its {$runtime} project: {$seen}.");
                }

                continue;
            }
            $hash = $real === false ? false : hash_file('sha256', $real);
            if ($hash === false) {
                throw new RuntimeException("{$name} ran {$seen}, which can no longer be read.");
            }
            $files[substr($seen, strlen($prefix))] = $hash;
        }
        if ($files === []) {
            throw new RuntimeException("The {$runtime} run loaded no file of {$name}, so it measured nothing about it.");
        }
        ksort($files);
        if ($candidate === null) {
            return $files;
        }

        self::assertCandidateUnchanged($candidate);
        foreach ($files as $file => $hash) {
            $source = $runtime === 'php' ? $candidate['path'].'/'.$file : 'phar://'.$clean($candidate['tarball']).'/package/'.$file;
            $original = is_file($source) ? hash_file('sha256', $source) : false;
            if ($original !== $hash) {
                throw new RuntimeException("{$name} ran a {$file} that is not the one in {$candidate['repo']} at {$candidate['commit']}.");
            }
        }

        return $files;
    }

    /**
     * The retained candidate is still, byte for byte, what lab:install-candidate recorded.
     *
     * @param  array<string,mixed>  $candidate
     */
    public static function assertCandidateUnchanged(array $candidate): void
    {
        $entry = $candidate['entry'];
        $history = new FixtureCandidateHistory((new SidecarCandidates)->root($candidate['repo']));
        if (! is_array($entry['artifact'] ?? null) || $history->snapshot($entry) !== $entry['artifact']) {
            throw new RuntimeException("The installed {$candidate['repo']} candidate no longer matches its recorded bytes.");
        }
        if (isset($candidate['tarball'])) {
            $actual = 'sha512-'.base64_encode((string) hash_file('sha512', $candidate['tarball'], true));
            if ($actual !== $candidate['integrity']) {
                throw new RuntimeException("The packed {$candidate['repo']} tarball does not have its recorded integrity.");
            }
            new PharData($candidate['tarball']); // refuses a file that is not a readable archive
        }
    }

    /** @return list<string> the local files a Node process's V8 coverage says it loaded */
    public static function nodeFiles(string $coverageDir): array
    {
        $files = [];
        foreach (glob($coverageDir.'/*.json') ?: [] as $report) {
            foreach (json_decode((string) file_get_contents($report), true, 512, JSON_THROW_ON_ERROR)['result'] ?? [] as $script) {
                $url = (string) ($script['url'] ?? '');
                if (str_starts_with($url, 'file://')) {
                    $path = rawurldecode(substr((string) preg_replace('/[?#].*$/', '', $url), 7));
                    $files[preg_match('#^/[A-Za-z]:/#', $path) === 1 ? substr($path, 1) : $path] = true;
                }
            }
        }

        return array_keys($files);
    }
}
