<?php

declare(strict_types=1);

namespace App\Lab\Pixel;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `pixel` benchmark's fixture: what a consumer's site installs.
 *
 * `package.json` names the packed fancy-pixel candidate as a `file:` tarball
 * (lab:install-candidate packs it), and npm installs it with its own
 * dependencies, as `npm install @particle-academy/fancy-pixel` would. Nothing is
 * built: the browser is served the package's own global build,
 * `dist/fancy-pixel.global.min.js`, which is what a consumer's `<script>` tag
 * loads from a CDN. The lab's own node_modules is never touched.
 *
 * Built once per key (the candidate's commit and integrity); `.fixture.json`
 * is written LAST.
 */
class PixelFixture
{
    public const PIXEL = 'fancy-pixel';

    public const BUNDLE = 'dist/fancy-pixel.global.min.js';

    private const FORMAT = 1;

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.pixel.root'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::PIXEL] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)) {
            return null;
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    public function key(): string
    {
        $c = $this->candidate();

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT,
            'candidate' => $c === null ? null : ['commit' => $c['commit'], 'integrity' => $c['integrity']]])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException('No fancy-pixel candidate is installed: run `php artisan lab:install-candidate fancy-pixel <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the pixel fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.fixture.json') ? json_decode((string) file_get_contents($dir.'/.fixture.json'), true) : null;
            if (is_array($info)) {
                LabGc::touch($dir);

                return $info + ['dir' => $dir, 'built_now' => false];
            }

            return $this->build($dir, $say) + ['dir' => $dir, 'built_now' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> */
    private function build(string $dir, callable $say): array
    {
        $candidate = (array) $this->candidate();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-pixel-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => [$candidate['name'] => 'file:'.str_replace('\\', '/', $candidate['tarball'])]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $say('pixel fixture: npm install');
        $t = microtime(true);
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund'], $dir,
            KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### npm install\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('npm install', $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        // Read back: node_modules must hold exactly the tarball packed from the commit.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$candidate['name']]['integrity'] ?? null;
        if ($installed !== $candidate['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-pixel: node_modules holds integrity '.($installed ?? 'none').", not the packed {$candidate['integrity']} (commit {$candidate['commit']}).");
        }
        if (! is_file($dir.'/node_modules/'.$candidate['name'].'/'.self::BUNDLE)) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-pixel: the package has no '.self::BUNDLE.', the file a consumer\'s <script> tag loads.');
        }

        $info = ['key' => basename($dir), 'candidate' => $candidate, 'built_at' => now()->toIso8601String(), 'timings_s' => ['npm install' => round(microtime(true) - $t, 1)]];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
