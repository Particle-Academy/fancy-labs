<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** A private Cargo project binds both JSON edges to the retained candidate. */
final class RustJsonHost
{
    public static function selected(): ?array
    {
        $entry = (new CandidateInstaller)->state()[RustPackages::JSON] ?? null;

        return $entry === null ? null : self::source($entry);
    }

    public static function source(array $entry): array
    {
        if (($entry['ecosystem'] ?? null) !== 'crates' || ($entry['kind'] ?? null) !== 'rust-source' || ($entry['name'] ?? null) !== 'fancy-json'
            || ! is_string($entry['path'] ?? null) || ! is_string($entry['version'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ($entry['artifact'] ?? null) !== (new FixtureCandidateHistory(self::root().'/candidates'))->snapshot($entry)) {
            throw new RuntimeException('The selected Rust JSON candidate has no exact retained source; released fallback refused.');
        }
        $manifest = (string) @file_get_contents($entry['path'].'/Cargo.toml');
        if (preg_match('/^name\s*=\s*"fancy-json"\s*$/m', $manifest) !== 1
            || preg_match('/^version\s*=\s*"'.preg_quote($entry['version'], '/').'"\s*$/m', $manifest) !== 1) {
            throw new RuntimeException('The Rust JSON candidate manifest differs from its selection.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['source_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))]);
    }

    public static function key(array $selected): string
    {
        return hash('sha256', json_encode(['format' => 1, 'selection' => self::fingerprint($selected), 'driver' => self::driverFiles()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public static function prepare(array $entry): array
    {
        $selected = self::source($entry);
        $key = self::key($selected);
        $dir = self::root().'/hosts/'.$key;
        if (is_file($dir.'/.built.json')) {
            return self::existing($selected, true);
        }
        if (is_dir($dir)) {
            throw new RuntimeException('An incomplete Rust candidate build is retained. Inspect its logs before selecting again.');
        }
        File::ensureDirectoryExists($dir);
        foreach (self::driverFiles() as $relative => $hash) {
            File::ensureDirectoryExists(dirname($dir.'/'.$relative));
            File::put($dir.'/'.$relative, File::get(base_path('lanes/rust/'.$relative)));
        }
        $manifest = File::get($dir.'/Cargo.toml');
        if (str_contains($manifest, '[patch.')) {
            throw new RuntimeException('The Rust lane already has source patches; candidate isolation must be reviewed.');
        }
        File::append($dir.'/Cargo.toml', "\n[patch.\"https://github.com/Particle-Academy/fancy-json-rs\"]\nfancy-json = { path = ".json_encode(str_replace('\\', '/', $selected['path']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)." }\n");
        File::put($dir.'/lab-json-source.txt', implode("\n", [$selected['version'], $selected['commit'], $selected['source_sha256'], $key])."\n");
        $inputs = self::projectFiles($dir);
        self::command($dir, 'update', ['update', '-p', 'fancy-json']);
        self::assertLock(File::get($dir.'/Cargo.lock'), $selected);
        $metadata = json_decode(self::command($dir, 'metadata', ['metadata', '--locked', '--format-version', '1']), true, flags: JSON_THROW_ON_ERROR);
        self::assertMetadata($metadata, $selected);
        self::command($dir, 'build', ['build', '--release', '--locked', '--target-dir', $dir.'/target']);
        self::source($selected);
        if (self::projectFiles($dir) !== $inputs) {
            throw new RuntimeException('The isolated Rust driver inputs changed while compiling.');
        }
        $binary = $dir.'/target/release/'.(PHP_OS_FAMILY === 'Windows' ? 'flabs-flow-lane.exe' : 'flabs-flow-lane');
        if (! is_file($binary)) {
            throw new RuntimeException('The isolated Rust candidate driver was not built.');
        }
        $record = ['key' => $key, 'selection' => self::fingerprint($selected), 'binary' => $binary,
            'binary_sha256' => hash_file('sha256', $binary), 'lock_sha256' => hash_file('sha256', $dir.'/Cargo.lock'),
            'metadata_sha256' => hash_file('sha256', $dir.'/cargo-metadata.log'), 'driver' => self::driverFiles(), 'project' => $inputs];
        File::put($dir.'/.built.json', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::existing($selected, true);
    }

    public static function existing(array $entry, bool $building = false): array
    {
        $selected = self::source($entry);
        $key = self::key($selected);
        $dir = self::root().'/hosts/'.$key;
        $record = is_file($dir.'/.built.json') ? json_decode(File::get($dir.'/.built.json'), true) : null;
        $expected = $dir.'/target/release/'.(PHP_OS_FAMILY === 'Windows' ? 'flabs-flow-lane.exe' : 'flabs-flow-lane');
        if (! is_array($record) || ($record['key'] ?? null) !== $key || ($record['selection'] ?? null) !== self::fingerprint($selected)
            || ($record['driver'] ?? null) !== self::driverFiles() || ($record['binary'] ?? null) !== $expected
            || (new SafePaths($dir))->contained($expected) === null || ! is_file($expected)
            || ($record['binary_sha256'] ?? null) !== hash_file('sha256', $expected)
            || ($record['lock_sha256'] ?? null) !== @hash_file('sha256', $dir.'/Cargo.lock')
            || ($record['metadata_sha256'] ?? null) !== @hash_file('sha256', $dir.'/cargo-metadata.log')) {
            throw new RuntimeException('The selected Rust JSON driver is missing, stale or changed. Reinstall the candidate; no shared driver fallback is allowed.');
        }
        if (($record['project'] ?? null) !== self::projectFiles($dir)) {
            throw new RuntimeException('The isolated Rust driver project no longer matches its built inputs.');
        }
        if (! $building && ($entry['runtime'] ?? null) !== $record) {
            throw new RuntimeException('The Rust driver no longer matches the candidate registry runtime checkpoint.');
        }
        self::assertMetadata(json_decode(File::get($dir.'/cargo-metadata.log'), true, flags: JSON_THROW_ON_ERROR), $selected);
        self::assertLock(File::get($dir.'/Cargo.lock'), $selected);

        return $record;
    }

    /** Verify retained bytes independently of a later lab or engine upgrade. */
    public static function verifySnapshot(array $entry): void
    {
        $selected = self::source($entry);
        $record = $entry['runtime'] ?? null;
        if (! is_array($record) || ! is_array($record['driver'] ?? null) || ! is_array($record['project'] ?? null)
            || ($record['selection'] ?? null) !== self::fingerprint($selected)) {
            throw new RuntimeException('The previous Rust candidate has no verifiable runtime checkpoint.');
        }
        $key = hash('sha256', json_encode(['format' => 1, 'selection' => self::fingerprint($selected), 'driver' => $record['driver']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $dir = self::root().'/hosts/'.$key;
        $binary = $dir.'/target/release/'.(PHP_OS_FAMILY === 'Windows' ? 'flabs-flow-lane.exe' : 'flabs-flow-lane');
        if (($record['key'] ?? null) !== $key || ($record['binary'] ?? null) !== $binary || ! is_file($dir.'/.built.json')
            || json_decode(File::get($dir.'/.built.json'), true) !== $record || (new SafePaths($dir))->contained($binary) === null || ! is_file($binary)
            || ($record['binary_sha256'] ?? null) !== hash_file('sha256', $binary)
            || ($record['lock_sha256'] ?? null) !== @hash_file('sha256', $dir.'/Cargo.lock')
            || ($record['metadata_sha256'] ?? null) !== @hash_file('sha256', $dir.'/cargo-metadata.log')) {
            throw new RuntimeException('The previous Rust candidate runtime bytes changed; exact restoration refused.');
        }
        $expected = [...array_diff(array_keys($record['driver']), ['Cargo.lock']), 'lab-json-source.txt'];
        if (array_keys($record['project']) !== $expected) {
            throw new RuntimeException('The previous Rust runtime project inventory changed.');
        }
        foreach ($record['project'] as $relative => $hash) {
            $path = (new SafePaths($dir))->contained($dir.'/'.$relative);
            if ($path === null || ! is_file($path) || hash_file('sha256', $path) !== $hash) {
                throw new RuntimeException('The previous Rust runtime project bytes changed.');
            }
        }
    }

    public static function verifyIdentity(array $selected, array $identity): array
    {
        $selected = self::source($selected);
        $expected = ['schema' => 'rust-json-execution.v1', 'name' => 'fancy-json', 'version' => $selected['version'],
            'commit' => $selected['commit'], 'source_sha256' => $selected['source_sha256'], 'host_key' => self::key($selected)];
        foreach ($expected as $field => $value) {
            if (($identity[$field] ?? null) !== $value) {
                throw new RuntimeException('The Rust JSON run identity does not match the selected candidate: '.$field);
            }
        }
        foreach (['parse', 'serialize'] as $operation) {
            if (! is_int($identity['calls'][$operation] ?? null) || $identity['calls'][$operation] < 1) {
                throw new RuntimeException('The Rust JSON candidate never executed '.$operation.'; loading a crate earns no credit.');
            }
        }

        return ['repo' => RustPackages::JSON, 'name' => 'fancy-json', 'ecosystem' => 'crates', 'version' => $selected['version'], 'reference' => $selected['commit']];
    }

    public static function assertMetadata(array $metadata, array $selected): void
    {
        $dir = self::root().'/hosts/'.self::key($selected);
        if (! is_string($metadata['workspace_root'] ?? null) || realpath($metadata['workspace_root']) !== realpath($dir)) {
            throw new RuntimeException('Cargo metadata belongs to another workspace, not the isolated candidate host.');
        }
        $packages = $metadata['packages'] ?? [];
        $json = array_values(array_filter($packages, static fn (array $p): bool => ($p['name'] ?? null) === 'fancy-json'));
        $flow = array_values(array_filter($packages, static fn (array $p): bool => ($p['name'] ?? null) === 'fancy-flow'));
        $root = array_values(array_filter($packages, static fn (array $p): bool => ($p['id'] ?? null) === ($metadata['resolve']['root'] ?? null)));
        $engine = array_values(array_filter(self::lockRecords(File::get(base_path('lanes/rust/Cargo.lock'))), static fn (array $p): bool => $p['name'] === 'fancy-flow'));
        if (count($json) !== 1 || count($flow) !== 1 || count($root) !== 1 || count($engine) !== 1
            || ($root[0]['name'] ?? null) !== 'flabs-flow-lane' || ! is_string($root[0]['manifest_path'] ?? null)
            || realpath($root[0]['manifest_path']) !== realpath($dir.'/Cargo.toml')
            || ($json[0]['version'] ?? null) !== $selected['version'] || ($json[0]['source'] ?? null) !== null
            || ! is_string($json[0]['manifest_path'] ?? null) || realpath($json[0]['manifest_path']) !== realpath($selected['path'].'/Cargo.toml')
            || ($flow[0]['version'] ?? null) !== $engine[0]['version'] || ($flow[0]['source'] ?? null) !== $engine[0]['source']) {
            throw new RuntimeException('Cargo did not resolve exactly the selected JSON source and pinned Flow engine.');
        }
        $nodes = array_column((array) ($metadata['resolve']['nodes'] ?? []), null, 'id');
        foreach ([$root[0]['id'], $flow[0]['id']] as $id) {
            if (! in_array($json[0]['id'], (array) ($nodes[$id]['dependencies'] ?? []), true)) {
                throw new RuntimeException('The direct and transitive Rust JSON dependencies do not use the same candidate.');
            }
        }
        preg_match_all('/^name\s*=\s*"([^"]+)"/m', (string) file_get_contents(base_path('lanes/rust/Cargo.lock')), $lockedNames);
        $allowed = $lockedNames[1];
        if (array_diff(array_column($packages, 'name'), $allowed) !== []) {
            throw new RuntimeException('The isolated Rust candidate unexpectedly added another package.');
        }
    }

    public static function fingerprint(array $selected): array
    {
        return array_intersect_key($selected, array_flip(['name', 'version', 'commit', 'artifact', 'source_sha256']));
    }

    public static function assertLock(string $text, array $selected): void
    {
        $records = self::lockRecords($text);
        $json = array_values(array_filter($records, static fn (array $p): bool => $p['name'] === 'fancy-json'));
        if (count($json) !== 1 || $json[0]['version'] !== $selected['version'] || $json[0]['source'] !== null || $json[0]['checksum'] !== null) {
            throw new RuntimeException('The isolated Cargo.lock does not contain exactly the selected local JSON crate.');
        }
        $other = static function (array $records): array {
            $records = array_values(array_filter($records, static fn (array $p): bool => $p['name'] !== 'fancy-json'));
            usort($records, static fn (array $a, array $b): int => [$a['name'], $a['version'], $a['source']] <=> [$b['name'], $b['version'], $b['source']]);

            return $records;
        };
        if ($other($records) !== $other(self::lockRecords(File::get(base_path('lanes/rust/Cargo.lock'))))) {
            throw new RuntimeException('An unrelated Cargo package moved while selecting the JSON candidate.');
        }
    }

    private static function lockRecords(string $text): array
    {
        $records = [];
        foreach (explode('[[package]]', str_replace("\r\n", "\n", $text)) as $block) {
            if (preg_match('/^name\s*=\s*"([^"]+)"\s*$/m', $block, $name) !== 1) {
                continue;
            }
            $record = ['name' => $name[1]];
            foreach (['version', 'source', 'checksum'] as $field) {
                preg_match('/^'.$field.'\s*=\s*"([^"]+)"\s*$/m', $block, $value);
                $record[$field] = $value[1] ?? null;
            }
            if ($record['version'] === null) {
                throw new RuntimeException('Cargo.lock contains an unidentified package version.');
            }
            $records[] = $record;
        }

        return $records;
    }

    private static function root(): string
    {
        return rtrim((string) config('lab.rust_candidates.root'), '/\\');
    }

    private static function driverFiles(): array
    {
        return AdvisorProvenance::files(base_path('lanes/rust'));
    }

    private static function projectFiles(string $dir): array
    {
        $files = [];
        foreach ([...array_diff(array_keys(self::driverFiles()), ['Cargo.lock']), 'lab-json-source.txt'] as $relative) {
            $path = (new SafePaths($dir))->contained($dir.'/'.$relative);
            if ($path === null || ! is_file($path)) {
                throw new RuntimeException('The isolated Rust project input is missing or escapes its host.');
            }
            $files[$relative] = hash_file('sha256', $path);
        }

        return $files;
    }

    private static function command(string $dir, string $phase, array $arguments): string
    {
        $cargoHome = getenv('CARGO_HOME') ?: (string) config('lab.rust_candidates.cargo_home');
        $result = Process::path($dir)->timeout((int) config('lab.rust_candidates.build_timeout_seconds', 1800))
            ->env(KitProcessEnv::make(':memory:', ['CARGO_HOME' => $cargoHome,
                'CARGO_BUILD_JOBS' => (string) config('lab.rust_candidates.build_jobs', 1)]))
            ->run([(string) config('lab.lanes.cargo'), ...$arguments]);
        File::put($dir.'/cargo-'.$phase.'.log', $result->output());
        File::put($dir.'/cargo-'.$phase.'.stderr.log', $result->errorOutput());
        if (! $result->successful()) {
            throw new RuntimeException('The Rust JSON candidate cannot resolve or build against the pinned lane: '.$phase.'. '.substr($result->errorOutput(), -1200));
        }

        return $result->output();
    }
}
