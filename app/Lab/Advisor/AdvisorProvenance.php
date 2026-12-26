<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use ReflectionClass;
use RuntimeException;

/** Also loaded by the isolated showcase: PHP only, no lab container or credentials. */
final class AdvisorProvenance
{
    public static function installed(string $host): array
    {
        $marker = self::json($host.'/.advisor-host.json');
        $records = $marker['candidates'] ?? [];
        if (! is_array($records) || ! is_string($marker['commit'] ?? null)
            || ($marker['key'] ?? null) !== self::cacheKey($marker['commit'], $records)) {
            throw new RuntimeException('Advisor provenance cache identity does not match its candidates.');
        }
        if (is_file($host.'/lab-candidates.json') && self::json($host.'/lab-candidates.json') !== $records) {
            throw new RuntimeException('Advisor candidate records disagree with the host provenance.');
        }
        if ($records === []) {
            return [];
        }
        if (! is_file($host.'/composer.json') || ! is_string($marker['manifest_sha256'] ?? null)
            || hash_file('sha256', $host.'/composer.json') !== $marker['manifest_sha256']) {
            throw new RuntimeException('Advisor showcase manifest or constraints changed after the candidate build.');
        }
        foreach (['showcase-composer.lock' => 'showcase_lock_sha256', 'composer.lock' => 'derived_lock_sha256',
            'advisor-lock-diff.json' => 'lock_diff_sha256', 'advisor-showcase-audit.json' => 'showcase_audit_sha256'] as $file => $field) {
            if (! is_file($host.'/'.$file) || ! is_string($marker[$field] ?? null) || hash_file('sha256', $host.'/'.$file) !== $marker[$field]) {
                throw new RuntimeException('Missing advisor provenance or changed lock difference: '.$file.'.');
            }
        }
        $lock = self::json($host.'/composer.lock');
        $installed = self::json($host.'/vendor/composer/installed.json');
        foreach ($records as $record) {
            $name = $record['name'];
            $expected = $record['commit'];
            if (! is_string($expected) || preg_match('/^[0-9a-f]{40}$/D', $expected) !== 1 || empty($record['files']) || empty($record['prefixes'])) {
                throw new RuntimeException("Missing advisor code provenance for {$name}.");
            }
            foreach (['lock' => $lock['packages'] ?? [], 'installed.json' => $installed['packages'] ?? []] as $source => $packages) {
                $matches = array_values(array_filter($packages, static fn (array $p): bool => ($p['name'] ?? null) === $name));
                if (count($matches) !== 1 || ($matches[0]['dist']['type'] ?? null) !== 'path'
                    || ($matches[0]['dist']['reference'] ?? null) !== $expected || ($matches[0]['dist']['url'] ?? null) !== $record['path']
                    || isset($matches[0]['source']) || ltrim((string) ($matches[0]['version'] ?? ''), 'v') !== $record['version']) {
                    throw new RuntimeException("Advisor {$source} provenance for {$name} does not match {$expected}.");
                }
            }
            $dir = realpath($host.'/vendor/'.$name);
            $vendor = realpath($host.'/vendor');
            if ($dir === false || $vendor === false || ! self::within($dir, $vendor)) {
                throw new RuntimeException("Advisor installed code for {$name} is not isolated in the host.");
            }
            if (self::files($dir) !== $record['files']) {
                throw new RuntimeException("Advisor installed code bytes for {$name} do not match {$expected}.");
            }
        }

        return $records;
    }

    public static function cacheKey(string $commit, array $candidates): string
    {
        ksort($candidates);

        return substr(hash('sha256', $commit.'|advisor-http-v1'.($candidates === [] ? '' : '|composer-v3|'.json_encode($candidates, JSON_THROW_ON_ERROR))), 0, 20);
    }

    /** Reflect only classes already loaded by the real advisor; never autoload to earn coverage. */
    public static function loaded(string $host): array
    {
        return self::observe($host, false)['proof'];
    }

    /** Every install is checked now; only reviewed MLM may await real late evidence. */
    public static function beforeCall(string $host): array
    {
        return self::observe($host, true);
    }

    /** Called only after the real HTTP kernel has terminated, not by CLI bootstrap. */
    public static function afterHttp(string $host): array
    {
        return self::observe($host, true, true);
    }

    private static function observe(string $host, bool $allowLate, bool $lateOnly = false): array
    {
        $records = self::installed($host);
        $providers = self::providerTypes();
        $proof = $deferred = [];
        foreach ($records as $repo => $record) {
            if ($lateOnly && ! self::mayLoadLate($repo, $record)) {
                continue;
            }
            $name = $record['name'];
            $directory = (string) realpath($host.'/vendor/'.$name);
            $files = [];
            foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
                if (! array_filter($record['prefixes'], static fn (string $prefix): bool => str_starts_with($class, $prefix))) {
                    continue;
                }
                $actual = (new ReflectionClass($class))->getFileName();
                $actual = $actual === false ? false : realpath($actual);
                if ($actual === false || ! self::within($actual, $directory)) {
                    throw new RuntimeException("Advisor loaded code for {$name} came from outside its selected install.");
                }
                $relative = substr(str_replace('\\', '/', $actual), strlen(str_replace('\\', '/', $directory)) + 1);
                if (! isset($record['files'][$relative]) || hash_file('sha256', $actual) !== $record['files'][$relative]) {
                    throw new RuntimeException("Advisor loaded code bytes for {$name} do not match {$record['commit']}.");
                }
                if (! isset($providers[$class])) {
                    $files[$relative] = $record['files'][$relative];
                }
            }
            if ($files === []) {
                if ($allowLate && self::mayLoadLate($repo, $record)) {
                    $deferred[$name] = $record['commit'];

                    continue;
                }
                throw new RuntimeException("Advisor has not loaded selected {$name} at {$record['commit']}; paid call refused.");
            }
            ksort($files);
            $proof[$name] = ['commit' => $record['commit'], 'files' => $files];
        }

        return ['proof' => $proof, 'deferred' => $deferred];
    }

    private static function mayLoadLate(string $repo, array $record): bool
    {
        return $repo === 'fancy-mlm-php' && ($record['name'] ?? null) === 'particle-academy/fancy-mlm';
    }

    /** Providers and their inherited support types are bootstrap, not exercised package behaviour. */
    private static function providerTypes(): array
    {
        $excluded = [];
        if (! class_exists('Illuminate\\Support\\ServiceProvider', false)) {
            return $excluded;
        }
        $visit = function (ReflectionClass $type) use (&$visit, &$excluded): void {
            if (isset($excluded[$type->getName()])) {
                return;
            }
            $excluded[$type->getName()] = true;
            foreach ([...$type->getTraits(), ...$type->getInterfaces()] as $support) {
                $visit($support);
            }
            if (($parent = $type->getParentClass()) !== false) {
                $visit($parent);
            }
        };
        foreach (get_declared_classes() as $class) {
            $type = new ReflectionClass($class);
            if ($type->isSubclassOf('Illuminate\\Support\\ServiceProvider')) {
                $visit($type);
            }
        }

        return $excluded;
    }

    /** Hash all installed files, including code not yet loaded; reject directory links and escapes. */
    public static function files(string $root): array
    {
        $root = realpath($root);
        if ($root === false) {
            throw new RuntimeException('Advisor installed code bytes are missing.');
        }
        $files = [];
        $walk = function (string $relative) use (&$walk, &$files, $root): void {
            foreach (scandir($root.'/'.$relative) ?: [] as $name) {
                if (in_array($name, ['.', '..', '.git'], true)) {
                    continue;
                }
                $key = $relative.$name;
                $path = $root.'/'.$key;
                $real = realpath($path);
                if ($real === false || ! self::within($real, $root)) {
                    throw new RuntimeException('Advisor installed code bytes contain a missing or escaping file.');
                }
                if (is_dir($path)) {
                    $normalize = static fn (string $s): string => DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('\\', '/', $s)) : $s;
                    if (is_link($path) || $normalize($real) !== $normalize($path)) {
                        throw new RuntimeException('Advisor installed code bytes contain a directory link.');
                    }
                    $walk($key.'/');
                } elseif (is_file($path)) {
                    $hash = hash_file('sha256', $path);
                    if ($hash === false) {
                        throw new RuntimeException('Advisor installed code bytes cannot be read.');
                    }
                    $files[$key] = $hash;
                } else {
                    throw new RuntimeException('Advisor installed code bytes contain a special file.');
                }
            }
        };
        $walk('');
        ksort($files);

        return $files;
    }

    /** Return only earned tuples; a missing reviewed late proof never erases other credit. */
    public static function assertReceipt(string $host, array $proof, array $used, array $late = []): array
    {
        $records = self::installed($host);
        $lateProof = self::lateProof($host, $records, $late);
        $credited = $used;
        $withheld = [];
        foreach ($records as $repo => $record) {
            $name = $record['name'];
            $actual = array_values(array_filter($used, static fn (array $p): bool => ($p['name'] ?? null) === $name));
            if (self::mayLoadLate($repo, $record)) {
                $actual = array_values(array_filter($used, static fn (array $p): bool => ($p['name'] ?? null) === $name || ($p['repo'] ?? null) === $repo));
                if (count($actual) > 1 || ($actual !== [] && (($actual[0]['name'] ?? null) !== $name || ($actual[0]['repo'] ?? null) !== $repo
                    || ($actual[0]['ecosystem'] ?? null) !== 'packagist' || ($actual[0]['reference'] ?? null) !== $record['commit']))) {
                    throw new RuntimeException("Advisor late provenance mismatch for {$name}: measured identity differs.");
                }
                $early = $proof[$name] ?? null;
                if ($early !== null) {
                    if (! is_array($early) || ($early['commit'] ?? null) !== $record['commit'] || empty($early['files'])) {
                        throw new RuntimeException("Advisor late provenance mismatch for {$name}: early identity differs.");
                    }
                    self::assertProofFiles($host, $record, $early);
                }
                // A model-call observation has no final HTTP outcome. It cannot
                // substitute for a successfully completed consumer request.
                $loaded = $lateProof[$name] ?? null;
                if ($loaded !== null && (($loaded['commit'] ?? null) !== $record['commit'] || empty($loaded['files']))) {
                    throw new RuntimeException("Advisor late provenance mismatch for {$name}: loaded identity differs.");
                }
                if ($loaded !== null) {
                    self::assertProofFiles($host, $record, $loaded);
                }
                if ($loaded === null || $actual === []) {
                    $withheld[$repo] = "Missing late measured HTTP proof or usage for {$name} at {$record['commit']}; only its credit is withheld.";
                    $credited = array_values(array_filter($credited, static fn (array $p): bool => ($p['name'] ?? null) !== $name && ($p['repo'] ?? null) !== $repo));

                    continue;
                }
            } else {
                $loaded = $proof[$name] ?? [];
            }
            if (count($actual) !== 1 || ($actual[0]['reference'] ?? null) !== $record['commit'] || ($loaded['commit'] ?? null) !== $record['commit'] || empty($loaded['files'])) {
                throw new RuntimeException("Missing measured advisor candidate receipt for {$name} at {$record['commit']}.");
            }
            self::assertProofFiles($host, $record, $loaded);
        }

        return ['used' => array_values($credited), 'withheld' => $withheld];
    }

    private static function lateProof(string $host, array $records, array $rows): array
    {
        $allowed = [];
        foreach ($records as $repo => $record) {
            if (self::mayLoadLate($repo, $record)) {
                $allowed[$record['name']] = $record;
            }
        }
        $proof = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_array($row['request'] ?? null)) {
                throw new RuntimeException('Invalid advisor HTTP shutdown provenance.');
            }
            $request = $row['request'] ?? [];
            if (($row['schema'] ?? null) !== 'flabs.advisor-late.v1' || ($row['phase'] ?? null) !== 'http-kernel-terminated'
                || ! is_string($request['method'] ?? null) || preg_match('/^[A-Z]+$/D', $request['method']) !== 1
                || ! is_string($request['path'] ?? null) || ! str_starts_with($request['path'], '/') || str_starts_with($request['path'], '//')
                || ! is_int($request['status'] ?? null) || $request['status'] < 100 || $request['status'] > 599
                || ! is_array($row['proof'] ?? null) || ! is_array($row['deferred'] ?? null)) {
                throw new RuntimeException('Invalid advisor HTTP shutdown provenance.');
            }
            if (array_key_exists('error', $row)) {
                throw new RuntimeException('Advisor late provenance mismatch: '.(is_string($row['error']) ? $row['error'] : 'invalid error marker'));
            }
            foreach ($row['proof'] as $name => $loaded) {
                $record = $allowed[$name] ?? null;
                if ($record === null || ! is_array($loaded) || ($loaded['commit'] ?? null) !== $record['commit'] || empty($loaded['files'])) {
                    throw new RuntimeException("Advisor late provenance mismatch for {$name}.");
                }
                self::assertProofFiles($host, $record, $loaded);
                if ($request['status'] >= 200 && $request['status'] < 300
                    && $request['path'] !== '/__advisor_lab' && ! str_starts_with($request['path'], '/__advisor_lab/')) {
                    $proof[$name] = ['commit' => $record['commit'], 'files' => array_replace($proof[$name]['files'] ?? [], $loaded['files'])];
                }
            }
            foreach ($row['deferred'] as $name => $commit) {
                if (! isset($allowed[$name]) || $allowed[$name]['commit'] !== $commit) {
                    throw new RuntimeException("Advisor late provenance mismatch for deferred {$name}.");
                }
            }
        }

        return $proof;
    }

    private static function assertProofFiles(string $host, array $record, array $loaded): void
    {
        $name = $record['name'];
        if (! is_array($loaded['files'] ?? null) || $loaded['files'] === []) {
            throw new RuntimeException("Advisor receipt code bytes are missing for {$name}.");
        }
        foreach ($loaded['files'] as $file => $hash) {
            if (! is_string($file) || ! is_string($hash) || ($record['files'][$file] ?? null) !== $hash || ! is_file($host.'/vendor/'.$name.'/'.$file)
                || hash_file('sha256', $host.'/vendor/'.$name.'/'.$file) !== $hash) {
                throw new RuntimeException("Advisor receipt code bytes differ for {$name}.");
            }
        }
    }

    private static function json(string $file): array
    {
        if (! is_file($file)) {
            throw new RuntimeException('Missing advisor provenance file: '.basename($file));
        }
        $value = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('Invalid advisor provenance file: '.basename($file));
        }

        return $value;
    }

    private static function within(string $file, string $root): bool
    {
        $file = str_replace('\\', '/', $file);
        $root = str_replace('\\', '/', $root);
        if (DIRECTORY_SEPARATOR === '\\') {
            $file = strtolower($file);
            $root = strtolower($root);
        }

        return str_starts_with($file, rtrim($root, '/').'/');
    }
}
