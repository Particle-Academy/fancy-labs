<?php

declare(strict_types=1);

namespace App\Lab\Template;

use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\Certify\SharedNpmCandidates;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `template-builder-v1` benchmark's browser fixture: what a consumer's
 * frontend installs to use the document builder.
 *
 * - `package.json` names the packed fancy-template-ui candidate as a `file:`
 *   tarball (lab:install-candidate packs it), plus the RELEASED peers it needs
 *   that the lab's own node_modules does not carry at the right version
 *   (RELEASES): react-fancy (overridden by its packed site-project candidate
 *   when selected), fancy-template with
 *   `$spread` and the `editor` key, and fancy-doc-commons. React resolves from
 *   the lab's node_modules one directory up. Installed with --legacy-peer-deps,
 *   so npm adds nothing it was not asked for.
 * - `app/` is lanes/template-builder/app, built with the lab's Vite into
 *   `dist/`, with source maps, so browser coverage maps to the package each
 *   function is in.
 *
 * The lab's own node_modules is never touched. Built once per key (the
 * candidate's commit and integrity, the releases and the fixture sources);
 * `.fixture.json` is written LAST.
 */
class BuilderFixture
{
    public const UI = 'fancy-template-ui';

    private const FORMAT = 1;

    /** Released peers the fixture installs beside the candidate (exact versions, from npm). */
    public const RELEASES = [
        '@particle-academy/react-fancy' => '6.29.0',
        '@particle-academy/fancy-template' => '0.5.0',
        '@particle-academy/fancy-doc-commons' => '0.4.0',
    ];

    /** The fixture sources, relative to lanes/template-builder. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'app/lab.css', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? ((string) config('lab.template.root').'/builder'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::UI] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)) {
            return null;
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/template-builder/'.$source));
        }
        $c = $this->candidate();

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'releases' => self::RELEASES,
            'candidate' => $c === null ? null : ['commit' => $c['commit'], 'integrity' => $c['integrity']],
            'react_fancy_candidate' => ReactFancyCandidate::fingerprint(ReactFancyCandidate::selected()),
            'shared_npm_candidates' => SharedNpmCandidates::fingerprint(SharedNpmCandidates::selected()),
            'expression_candidate' => ExpressionCandidate::fingerprint(ExpressionCandidate::selected()), 'sources' => $sources])), 0, 12);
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
            throw new RuntimeException('No fancy-template-ui candidate is installed: run `php artisan lab:install-candidate fancy-template-ui <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the template-builder fixture build lock.');
        }
        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.fixture.json') ? json_decode((string) file_get_contents($dir.'/.fixture.json'), true) : null;
            if (is_array($info)) {
                ReactFancyCandidate::verifySelection($dir, $info['react_fancy_candidate'] ?? null);
                SharedNpmCandidates::verifySelection($dir, $info['shared_npm_candidates'] ?? []);
                ExpressionCandidate::verifySelection($info['expression_candidate'] ?? null);
                if (($info['expression_candidate'] ?? null) !== null) {
                    ExpressionCandidate::verifyNpm($dir, $info['expression_candidate']);
                }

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
        $peer = ReactFancyCandidate::selected();
        $cores = SharedNpmCandidates::selected();
        $expression = ExpressionCandidate::selected();
        $releases = self::RELEASES;
        foreach ($cores as $core) {
            unset($releases[$core['name']]);
        }
        if ($peer !== null) {
            unset($releases[ReactFancyCandidate::NAME]);
        }
        $dependencies = [$candidate['name'] => 'file:'.str_replace('\\', '/', $candidate['tarball'])] + $releases;
        if ($peer !== null) {
            $dependencies[ReactFancyCandidate::NAME] = 'file:'.str_replace('\\', '/', $peer['tarball']);
        }
        if ($expression !== null) {
            $dependencies[ExpressionCandidate::NPM] = 'file:'.str_replace('\\', '/', $expression['npm']['tarball']);
        }
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/template-builder/'.$source), $dir.'/'.$source);
            }
        }
        File::put($dir.'/package.json', json_encode(SharedNpmCandidates::manifest(['name' => 'flabs-template-builder-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => $dependencies], $cores), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = KitProcessEnv::make($dir.'/unused.sqlite');
        $timings = [];
        $step = function (string $name, array $command, array $extra = []) use (&$timings, $dir, $env, $say): void {
            $say("template-builder fixture: {$name}");
            $t = microtime(true);
            $process = new Process($command, $dir, $env + $extra, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($dir.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $step('npm install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund', '--legacy-peer-deps']);
        SharedNpmCandidates::verifySelection($dir, $cores);
        if ($peer !== null) {
            ReactFancyCandidate::verifyInstalled($dir, $peer);
        }
        if ($expression !== null) {
            ExpressionCandidate::verifyNpm($dir, $expression);
        }

        // Read back: node_modules must hold exactly the tarball packed from the
        // commit, and exactly the releases named, nothing resolved around them.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$candidate['name']]['integrity'] ?? null;
        if ($installed !== $candidate['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-template-ui: node_modules holds integrity '.($installed ?? 'none').", not the packed {$candidate['integrity']} (commit {$candidate['commit']}).");
        }
        foreach ($releases as $name => $version) {
            $got = $hidden['packages']['node_modules/'.$name]['version'] ?? null;
            if ($got !== $version) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$name}: node_modules holds ".($got ?? 'nothing').", not the release {$version}.");
            }
        }

        $step('vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/template-builder/vite.config.mjs')],
            ['TB_APP_ROOT' => $dir.'/app', 'TB_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }
        ReactFancyCandidate::verifySelection($dir, $peer);
        SharedNpmCandidates::verifySelection($dir, $cores);

        $info = ['key' => basename($dir), 'candidate' => $candidate, 'releases' => $releases, 'react_fancy_candidate' => $peer,
            'expression_candidate' => $expression, 'shared_npm_candidates' => $cores, 'built_at' => now()->toIso8601String(), 'timings_s' => $timings];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
