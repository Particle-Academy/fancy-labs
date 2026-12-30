<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

final class NativeFixture
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[NativePackages::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'fixture-tarball' || ($entry['ecosystem'] ?? null) !== 'npm'
            || ($entry['name'] ?? null) !== NativePackages::NAME || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball'])
            || ($entry['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true))) {
            throw new RuntimeException('Install an exact packed react-native-fancy candidate before this test.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory((new SidecarCandidates)->root(NativePackages::REPO)))->snapshot($entry)) {
            throw new RuntimeException('The retained native candidate artifact changed.');
        }

        return $entry;
    }

    /** Every installed package file, not just an import or a version probe. */
    public static function modules(string $directory, array $candidate): array
    {
        $package = $directory.'/node_modules/'.NativePackages::NAME;
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(File::get($directory.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $entry = $lock['packages']['node_modules/'.NativePackages::NAME] ?? [];
            if (($entry['version'] ?? null) !== $candidate['version'] || ($entry['integrity'] ?? null) !== $candidate['integrity']) {
                throw new RuntimeException('The native consumer lock does not name the selected artifact.');
            }
        }
        $archive = new PharData($candidate['tarball']);
        $expected = [];
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile() && preg_match('#/package/(.+)$#', str_replace('\\', '/', $file->getPathname()), $match) === 1) {
                if ($file->isLink() || str_contains($match[1], '../')) {
                    throw new RuntimeException('A linked native package file is not verifiable.');
                }
                $expected[$match[1]] = hash('sha256', $file->getContent());
            }
        }
        $actual = [];
        if (is_link($package) || ! is_dir($package)) {
            throw new RuntimeException('The native consumer needs its own installed package directory.');
        }
        foreach (File::allFiles($package, true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            if ($file->isLink()) {
                throw new RuntimeException('Linked installed native bytes are not verifiable.');
            }
            $actual[$relative] = hash_file('sha256', $file->getPathname());
        }
        ksort($actual);
        ksort($expected);
        $manifest = json_decode(File::get($package.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($actual !== $expected || ($manifest['name'] ?? null) !== NativePackages::NAME || ($manifest['version'] ?? null) !== $candidate['version']) {
            throw new RuntimeException('Installed native bytes differ from the selected packed candidate.');
        }
        foreach (['dist/index.js', 'dist/index.cjs', 'dist/index.d.ts', 'dist/index.d.cts'] as $entry) {
            if (! isset($actual[$entry])) {
                throw new RuntimeException('The native candidate is missing '.$entry);
            }
        }

        return $actual;
    }

    public static function bundle(string $directory, string $platform, array $modules): array
    {
        $root = $directory.'/out-'.$platform;
        $bytes = self::bound('map_bytes');
        $found = [];
        $artifacts = [];
        foreach (File::allFiles($root, true) as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('A linked Expo artifact is not verifiable.');
            }
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $artifacts[$relative] = hash_file('sha256', $file->getPathname());
            if (! str_ends_with($relative, '.map')) {
                continue;
            }
            if ($file->getSize() > $bytes) {
                throw new RuntimeException('The Expo source map exceeds its configured bound.');
            }
            $map = json_decode(File::get($file->getPathname()), true, flags: JSON_THROW_ON_ERROR);
            foreach ($map['sources'] ?? [] as $index => $source) {
                if (is_string($source) && str_contains(str_replace('\\', '/', $source), '/node_modules/'.NativePackages::NAME.'/dist/')) {
                    $content = $map['sourcesContent'][$index] ?? null;
                    $found[] = ['source' => $source, 'sha256' => is_string($content) ? hash('sha256', $content) : null];
                }
            }
        }
        if (count($found) !== 1 || ! str_ends_with($found[0]['source'], '/dist/index.js') || $found[0]['sha256'] !== ($modules['dist/index.js'] ?? null)
            || ! array_filter(array_keys($artifacts), static fn (string $path): bool => preg_match('#/_expo/static/js/'.$platform.'/|^_expo/static/js/'.$platform.'/#', $path) === 1 && ! str_ends_with($path, '.map'))) {
            throw new RuntimeException('The '.$platform.' bundle does not contain the selected native ESM entry exactly once.');
        }
        ksort($artifacts);

        return ['platform' => $platform, 'candidate_modules' => $found, 'artifacts' => $artifacts];
    }

    public static function loaded(string $directory, array $modules): array
    {
        $loaded = json_decode(File::get($directory.'/native-loaded.json'), true, flags: JSON_THROW_ON_ERROR);
        $expected = realpath($directory.'/node_modules/'.NativePackages::NAME.'/dist/index.cjs');
        if ($expected === false || ! is_string($loaded['path'] ?? null) || realpath($loaded['path']) !== $expected
            || ($loaded['sha256'] ?? null) !== ($modules['dist/index.cjs'] ?? null) || hash_file('sha256', $expected) !== $loaded['sha256']) {
            throw new RuntimeException('The native behaviour tests loaded a different package entry.');
        }

        return $loaded;
    }

    public static function bound(string $key): int
    {
        $value = config('lab.native_ui.'.$key);
        if (! is_int($value) || $value < 1) {
            throw new RuntimeException('Invalid native consumer bound: '.$key);
        }

        return $value;
    }

    public static function command(string $directory, string $phase, array $command): int
    {
        $env = KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true', 'EXPO_NO_TELEMETRY' => '1', 'CI' => '1',
            'JEST_TIMEOUT_MS' => (string) self::bound('case_timeout_ms'), 'NATIVE_FIXTURE' => $directory,
            'UV_THREADPOOL_SIZE' => '1', 'RAYON_NUM_THREADS' => '1', 'GOMAXPROCS' => '1']);
        $process = new Process($command, $directory, $env, null, self::bound('command_timeout'));
        $process->run();
        File::put($directory.'/'.$phase.'.log', $process->getOutput().$process->getErrorOutput());
        $exit = $process->getExitCode() ?? -1;
        File::put($directory.'/'.$phase.'-exit.json', json_encode(['exit' => $exit, 'seconds' => $process->getLastOutputTime() === null ? null : $process->getLastOutputTime() - $process->getStartTime()], JSON_THROW_ON_ERROR));

        return $exit;
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing native consumer evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        $manifest = json_decode(File::get(base_path('lanes/native-ui/consumer.json')), true, flags: JSON_THROW_ON_ERROR);
        $manifest['dependencies'][NativePackages::NAME] = 'file:'.str_replace('\\', '/', $candidate['tarball']);
        File::put($directory.'/package.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $host = [];
        foreach (File::allFiles(base_path('lanes/native-ui/host'), true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $target = $directory.'/'.$relative;
            File::ensureDirectoryExists(dirname($target));
            File::copy($file->getPathname(), $target);
            $host[$relative] = hash_file('sha256', $target);
        }
        if (self::command($directory, 'install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund']) !== 0) {
            throw new RuntimeException('The isolated Expo consumer install failed; see install.log.');
        }
        $modules = self::modules($directory, $candidate);
        if (self::selected() !== $candidate) {
            throw new RuntimeException('The selected native candidate changed during installation.');
        }

        return ['dir' => $directory, 'candidate' => $candidate, 'modules' => $modules, 'host' => $host];
    }
}
