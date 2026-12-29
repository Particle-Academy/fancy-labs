<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\Certify\SharedNpmCandidates;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The `agent-chat` benchmark's browser fixture project: what a consumer's
 * frontend installs.
 *
 * - `package.json` names the packed candidates of fancy-chat-ui and
 *   fancy-chat-js as `file:` tarballs (lab:install-candidate packs them), and
 *
 *   @particle-academy/react-fancy from the packed site-project candidate when
 *   selected, otherwise at the version the UI candidate is BUILT AND
 *   TESTED against: read out of that tarball's own package.json (its
 *   devDependency pin, else its peer range), never typed here. fancy-chat-ui
 *   needs react-fancy features no npm release has yet (6.27, a git commit), so
 *   the lab's own react-fancy cannot stand in. Installed with
 *   --legacy-peer-deps, so npm adds nothing it was not asked for; React itself
 *   resolves from the lab's node_modules, one directory up.
 * - `app/` is lanes/agent-chat/app, built with the lab's Vite into `dist/`,
 *   with source maps, so browser coverage maps to the package each function is in.
 *
 * The lab's own node_modules is never touched. Built once per key and
 * read-only after; `.fixture.json` is written LAST.
 */
class AgentChatFixture
{
    public const UI = 'fancy-chat-ui';

    public const JS = 'fancy-chat-js';

    public const REACT_FANCY = '@particle-academy/react-fancy';

    private const FORMAT = 1;

    /** The fixture sources, relative to lanes/agent-chat. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.agent_chat.root'), '/\\');
    }

    /** @return array<string, array{name:string, commit:string, tarball:string, integrity:string, version:?string}> the packed npm candidates, by repo */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach ([self::JS, self::UI] as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'fixture-tarball' && is_string($c['tarball'] ?? null) && is_string($c['integrity'] ?? null)) {
                $out[$repo] = ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
                    'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
            }
        }

        return $out;
    }

    /** The packed candidate when selected, else the UI's devDependency/peer range. */
    public function reactFancy(): string
    {
        $selected = ReactFancyCandidate::selected();
        if ($selected !== null) {
            return 'file:'.str_replace('\\', '/', $selected['tarball']);
        }
        $ui = $this->candidates()[self::UI] ?? throw new RuntimeException('No fancy-chat-ui candidate is installed: run `php artisan lab:install-candidate fancy-chat-ui <sha>`.');
        try {
            $manifest = json_decode((string) file_get_contents('phar://'.str_replace('\\', '/', (new PharData($ui['tarball']))->getPath()).'/package/package.json'), true);
        } catch (Throwable $e) {
            throw new RuntimeException("Cannot read package.json in the fancy-chat-ui tarball {$ui['tarball']}: ".$e->getMessage());
        }
        $spec = $manifest['devDependencies'][self::REACT_FANCY] ?? $manifest['peerDependencies'][self::REACT_FANCY] ?? null;
        if (! is_string($spec) || $spec === '') {
            throw new RuntimeException('The fancy-chat-ui candidate names no '.self::REACT_FANCY.'.');
        }

        return $spec;
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/agent-chat/'.$source));
        }
        $candidates = array_map(static fn (array $c): array => ['commit' => $c['commit'], 'integrity' => $c['integrity']], $this->candidates());

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'candidates' => $candidates,
            'react_fancy_candidate' => ReactFancyCandidate::fingerprint(ReactFancyCandidate::selected()),
            'shared_npm_candidates' => SharedNpmCandidates::fingerprint(SharedNpmCandidates::selected()), 'sources' => $sources])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /**
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        foreach ([self::UI, self::JS] as $repo) {
            if (! isset($this->candidates()[$repo])) {
                throw new RuntimeException("No {$repo} candidate is installed: run `php artisan lab:install-candidate {$repo} <sha>`.");
            }
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the agent-chat fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.fixture.json') ? json_decode((string) file_get_contents($dir.'/.fixture.json'), true) : null;
            if (is_array($info)) {
                ReactFancyCandidate::verifySelection($dir, $info['react_fancy_candidate'] ?? null);
                SharedNpmCandidates::verifySelection($dir, $info['shared_npm_candidates'] ?? []);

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
        $candidates = $this->candidates();
        $peer = ReactFancyCandidate::selected();
        $cores = SharedNpmCandidates::selected();
        $reactFancy = $this->reactFancy();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/agent-chat/'.$source), $dir.'/'.$source);
            }
        }

        $dependencies = [self::REACT_FANCY => $reactFancy];
        foreach ($candidates as $c) {
            $dependencies[$c['name']] = 'file:'.str_replace('\\', '/', $c['tarball']);
        }
        ksort($dependencies);
        File::put($dir.'/package.json', json_encode(SharedNpmCandidates::manifest(['name' => 'flabs-agent-chat-fixture', 'private' => true, 'type' => 'module', 'dependencies' => $dependencies], $cores),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = KitProcessEnv::make($dir.'/unused.sqlite');
        $timings = [];
        $step = function (string $name, array $command, array $extra = []) use (&$timings, $dir, $env, $say): void {
            $say("agent-chat fixture: {$name}");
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

        // Read back: node_modules must hold exactly the tarballs packed from the commits.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        foreach ($candidates as $repo => $c) {
            $installed = $hidden['packages']['node_modules/'.$c['name']]['integrity'] ?? null;
            if ($installed !== $c['integrity']) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$repo}: node_modules holds integrity ".($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
            }
        }
        foreach ([...array_column($candidates, 'name'), self::REACT_FANCY] as $name) {
            $manifest = json_decode((string) @file_get_contents($dir.'/node_modules/'.$name.'/package.json'), true) ?: [];
            $main = is_string($manifest['module'] ?? null) ? $manifest['module'] : ($manifest['main'] ?? null);
            if (! is_string($main) || ! is_file($dir.'/node_modules/'.$name.'/'.ltrim($main, './'))) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$name} installed without its entry file ".var_export($main, true).': nothing could import it.');
            }
        }

        $step('vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/agent-chat/vite.config.mjs')],
            ['AC_APP_ROOT' => $dir.'/app', 'AC_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }
        ReactFancyCandidate::verifySelection($dir, $peer);
        SharedNpmCandidates::verifySelection($dir, $cores);

        $lock = json_decode((string) @file_get_contents($dir.'/package-lock.json'), true)['packages'] ?? [];
        $info = [
            'key' => basename($dir),
            'candidates' => $candidates,
            'react_fancy_candidate' => $peer,
            'shared_npm_candidates' => $cores,
            'react_fancy' => ['spec' => $reactFancy, 'version' => $lock['node_modules/'.self::REACT_FANCY]['version'] ?? null, 'resolved' => $lock['node_modules/'.self::REACT_FANCY]['resolved'] ?? null],
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
