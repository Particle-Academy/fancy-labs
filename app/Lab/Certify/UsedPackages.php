<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\Sidecar\SidecarPackages;
use RuntimeException;

/**
 * Which first-party packages a run USED, each with the commit it resolved to.
 *
 * Derived, never hand-written (owner, 2026-11-10: a benchmark covers the
 * packages it actually exercises). Two sources:
 *
 * ## A lane, from its roots and the lab's INSTALLED lockfiles
 *
 * The roots are what the lane's code path calls: the writer or engine it ran,
 * plus the agent stack when a model was involved (prism-harness for every model
 * build or model review, fancy-flow-mcp and prism-mcp for a flow build, charlotte
 * for a site build, prism-browser for every site capture). Each root's
 * first-party dependency closure is then read from what is installed --
 * `vendor/composer/installed.json`, `package-lock.json`, `lanes/rust/Cargo.lock`
 * -- so a dependency the root pulls in is covered too, at the commit that was
 * really installed.
 * The headless Node flow entrypoints use their reviewed execution contract,
 * rather than claiming the optional UI peers of the full editor package.
 * New Node writer/engine probes name only their verified root. Compatibility
 * credit additionally requires a matching completed native run/write in that
 * same lane. It is not own-function measurement and never includes a closure.
 * Measured fixtures and unmarked history retain their existing meaning.
 *
 * ## A generated project, from ITS lockfiles and what LOADED
 *
 * For a benchmark whose output is a whole project (a kit site), `fromProject()`
 * intersects the project's composer.lock and package-lock.json with the set of
 * packages whose code ran during the run (V8 coverage mapped through source
 * maps, and a recording PHP autoloader: App\Lab\KitSite). A package that is
 * locked but never loaded is not "used"; `projectUsage()` lists it under
 * `installed_not_loaded` so the gap stays visible. An import or a lockfile
 * entry is a claim; only executed code is evidence (plan section 3).
 *
 * A kit host is itself the starter kit at a commit, so the starter kit
 * (`fancy-starter-kit`, packagist) is credited the same way: at the
 * `starter_commit` the host's build recorded, when the starter kit's own
 * classes loaded (LoadedClasses), else listed under `installed_not_loaded`.
 *
 * ## The commit
 *
 * Composer: the package's source reference. npm: the commit in a git `resolved`
 * URL, else the manifest's gitHead. A registry install of an npm package has
 * neither, and is recorded with a null reference: it counts towards COVERAGE
 * (the run used it) but can never certify a commit. Install the candidate from
 * git (`lab:install-candidate`) to certify one.
 */
final class UsedPackages
{
    private const SHA = '/^[0-9a-f]{40}$/';

    /**
     * What a settled lane used.
     *
     * @param  array<string,mixed>  $stack
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function forLane(string $lab, string $runtime, string $builder, string $reviewPolicy, array $stack, ?string $base = null): array
    {
        $base ??= base_path();
        $model = $builder === 'model';
        $composer = [];
        $npm = [];
        $direct = [];
        $measuredNpm = [];

        $named = static fn (string $key): ?string => is_array($stack[$key] ?? null) ? ($stack[$key]['name'] ?? null) : null;

        foreach (['writer', 'engine'] as $key) {
            $name = $named($key);
            if ($name === null) {
                continue;
            }
            if ($runtime === 'node' && in_array($stack[$key]['provenance'] ?? null, ['identity-only', 'flow-attempt-unmeasured'], true)) {
                // New version probes earn neither root nor dependency credit.
                // Unmarked historical observations keep their existing meaning.
                continue;
            }
            if ($runtime === 'node' && ($stack[$key]['provenance'] ?? null) === 'root-probe') {
                if (($root = self::completedProbeRoot($stack[$key])) !== null) {
                    $measuredNpm[] = $root;
                }

                continue;
            }
            if ($runtime === 'node' && array_key_exists('used_packages', $stack[$key])) {
                $measured = $stack[$key]['used_packages'];
                $root = is_array($measured) ? collect($measured)->firstWhere('name', $name) : null;
                if (! is_array($root) || ($root['ecosystem'] ?? null) !== 'npm' || ($root['reference'] ?? null) !== ($stack[$key]['reference'] ?? null)
                    || ($root['version'] ?? null) !== ($stack[$key]['version'] ?? null)) {
                    throw new RuntimeException('The Node lane has incomplete measured package provenance; shared fallback refused.');
                }
                $measuredNpm = [...$measuredNpm, ...$measured];

                continue;
            }

            match ($runtime) {
                'php' => $composer[] = $name,
                'node' => $npm[] = $name,
                default => $direct[] = $key,
            };
        }

        $reviewed = match ($lab) {
            'documents' => true,                      // controls are judged by the rubric review too
            'sites' => $reviewPolicy === 'model',
            default => false,                         // a flow control is judged structurally
        };

        if ($model || $reviewed) {
            $composer[] = 'particle-academy/prism-harness';
        }

        if ($lab === 'flow' && $model) {
            $composer[] = 'particle-academy/fancy-flow-mcp';
            $composer[] = 'particle-academy/prism-mcp';
        }

        // A one-page site lane captures through the prism-browser sidecar. A kit
        // site lane does not: it inspects in its own browser, and what it used
        // is measured from the project (UsedPackages::fromProject).
        if ($lab === 'sites' && ! in_array($stack['instrument'] ?? null, ['react-native', 'audio-consumer', 'tui-consumer', 'catalog-node', 'catalog-laravel', 'features-python', 'pdf-reader-python', 'chat-python', 'catalog-python', 'trading-core', 'flow-mcp-node', 'kit-site', 'kit-copilot', 'sidecar-auth', 'passkeys', 'cowork', 'agent-chat', 'pwa-lifecycle', 'devtools-panel', 'code-editor', 'chart-mail', 'hash-chain', 'agent-flo', 'terminal-host', 'terminal-pty', 'cli', 'fun-lab', 'sign', 'template', 'pixel', 'graph', 'map', 'screens', 'http-guard', 'git-adapter', 'laravel-jobs', 'laravel-host', 'connector-forward', 'advisor', 'inertia-server', 'language-twins'], true)) {
            $composer[] = 'particle-academy/prism-browser';
            if ($model && $named('builder') !== null) {
                $composer[] = (string) $named('builder');
            }
        }

        $used = [
            ...$measuredNpm,
            ...self::composerClosure(self::installedComposer($base), $composer),
            ...self::npmClosure($base, $npm),
        ];

        foreach ($direct as $key) {
            $entry = $stack[$key];
            if ($runtime === 'rust') {
                $used = [...$used, ...self::cargoClosure($base.'/lanes/rust/Cargo.lock', [(string) $entry['name']])];

                continue;
            }

            // Python: the lane reports its own distribution and commit.
            $used[] = self::entry(self::repoFor((string) $entry['name'], 'pypi', null), (string) $entry['name'], 'pypi',
                $entry['version'] ?? null, $entry['reference'] ?? null);
        }

        $used = array_values(array_filter($used, static fn (array $entry): bool => ! HeadlessFlowPackages::dependencyClaim($entry, $lab, $runtime, $stack)));

        return self::unique($used);
    }

    /**
     * What a generated project USED: its lockfiles intersected with the
     * packages whose code was measured as LOADED during the run.
     *
     * Never the lockfile closure: a package locked as a dependency of another
     * is credited only if its own code ran. `null` (nothing was measured) and
     * an empty set both mean nothing is credited.
     *
     * @param  list<string>|null  $loaded  npm and Composer package names whose code ran
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function fromProject(string $dir, ?array $loaded = null): array
    {
        return self::projectUsage($dir, $loaded ?? [])['used'];
    }

    /**
     * `used` (locked AND loaded) and `installed_not_loaded` (locked, first-party,
     * never ran), each with its commit.
     *
     * Fails closed -- throws -- when a loaded package's lockfile entry does not
     * match what is installed: a version the lock names but the install does not
     * hold, a Composer reference that differs between composer.lock and
     * vendor/composer/installed.json, or a candidate tarball whose integrity is
     * not the one its `lab-candidates.json` record names. A benchmark of code
     * other than the code the lockfile names would otherwise be certified as it.
     *
     * A candidate tarball's commit comes from its record (`lab:install-candidate
     * --into=site-project`), and only once its integrity matches the lock.
     *
     * @param  list<string>  $loaded
     * @return array{used: list<array<string,mixed>>, installed_not_loaded: list<array<string,mixed>>}
     */
    public static function projectUsage(string $dir, array $loaded): array
    {
        $loadedSet = array_fill_keys(array_map('strtolower', $loaded), true);
        $used = [];
        $idle = [];

        $lock = is_file($dir.'/composer.lock') ? (json_decode((string) file_get_contents($dir.'/composer.lock'), true) ?: []) : [];
        $installed = [];
        foreach (self::installedComposer($dir) as $p) {
            $installed[strtolower((string) ($p['name'] ?? ''))] = $p;
        }

        $candidates = is_file($dir.'/lab-candidates.json') ? (json_decode((string) file_get_contents($dir.'/lab-candidates.json'), true) ?: []) : [];
        $samePath = static fn (mixed $a, mixed $b): bool => is_string($a) && is_string($b)
            && rtrim(strtolower(str_replace('\\', '/', $a)), '/') === rtrim(strtolower(str_replace('\\', '/', $b)), '/');

        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $p) {
            $name = strtolower((string) ($p['name'] ?? ''));
            if (! self::firstPartyComposer($name)) {
                continue;
            }
            $reference = isset($p['source']['reference']) ? (string) $p['source']['reference'] : null;
            // A Composer candidate (KitSiteHost::composerInstalls): a `path` dist
            // with no source. Its tree is compared by the dist reference Composer
            // hashed, and it is credited at the commit its record names, only
            // when the lock's path IS that record's tree.
            $pathDist = ($p['dist']['type'] ?? null) === 'path' && ! isset($p['source']);
            $compare = $pathDist ? (string) ($p['dist']['reference'] ?? '') : $reference;
            $recordRepo = null;
            if ($pathDist) {
                $record = null;
                foreach ($candidates as $repoKey => $c) {
                    if (is_array($c) && ($c['kind'] ?? null) === 'composer' && strtolower((string) ($c['name'] ?? '')) === $name && $samePath($c['path'] ?? null, $p['dist']['url'] ?? null)) {
                        $record = $c;
                        // The record is keyed by the REPO: a path dist has no
                        // source URL to read it from, and the package name is
                        // not always the repo (fancy-passkeys is fancy-passkeys-php).
                        $recordRepo = is_string($repoKey) ? $repoKey : null;
                    }
                }
                $reference = $record !== null ? strtolower((string) $record['commit']) : null;
            }
            $entry = self::entry($recordRepo ?? self::repoFor($name, 'packagist', (string) ($p['source']['url'] ?? '')), $name, 'packagist',
                isset($p['version']) ? (string) $p['version'] : null, $reference);

            if (! isset($loadedSet[$name])) {
                $idle[] = $entry;

                continue;
            }

            $actual = $installed[$name] ?? null;
            if ($pathDist) {
                if ($reference === null) {
                    throw new RuntimeException("{$name} loaded from a path repository (".(string) ($p['dist']['url'] ?? '?').') that is not a recorded lab candidate. The run measured code the lockfile does not describe.');
                }
                if ($actual === null || ($actual['dist']['type'] ?? null) !== 'path' || ! $samePath($actual['dist']['url'] ?? null, $p['dist']['url'] ?? null)
                    || (string) ($actual['dist']['reference'] ?? '') !== $compare) {
                    throw new RuntimeException("{$name} loaded, but vendor does not hold the candidate tree composer.lock names. The run measured code the lockfile does not describe.");
                }
                $used[] = $entry;

                continue;
            }
            if ($actual === null || strtolower((string) ($actual['source']['reference'] ?? $actual['dist']['reference'] ?? '')) !== strtolower((string) $reference)) {
                throw new RuntimeException("{$name} loaded, but composer.lock names {$reference} and vendor holds "
                    .(string) ($actual['source']['reference'] ?? 'nothing').'. The run measured code the lockfile does not describe.');
            }
            $used[] = $entry;
        }

        $npmLock = is_file($dir.'/package-lock.json') ? (json_decode((string) file_get_contents($dir.'/package-lock.json'), true) ?: []) : [];
        $candidates = is_file($dir.'/lab-candidates.json') ? (json_decode((string) file_get_contents($dir.'/lab-candidates.json'), true) ?: []) : [];
        $candidateByName = [];
        foreach ($candidates as $record) {
            $candidateByName[strtolower((string) ($record['name'] ?? ''))] = $record;
        }

        foreach ($npmLock['packages'] ?? [] as $path => $record) {
            if (! is_string($path) || preg_match('#^node_modules/(@particle-academy/[a-z0-9._-]+)$#i', $path, $m) !== 1 || ! is_array($record)) {
                continue;
            }
            $name = strtolower($m[1]);
            $manifestFile = $dir.'/node_modules/'.$name.'/package.json';
            $manifest = is_file($manifestFile) ? (json_decode((string) file_get_contents($manifestFile), true) ?: []) : null;

            $resolved = (string) ($record['resolved'] ?? '');
            $hash = strrpos($resolved, '#');
            $reference = $hash === false ? null : strtolower(substr($resolved, $hash + 1));
            if ($reference === null || preg_match(self::SHA, $reference) !== 1) {
                $reference = is_string($manifest['gitHead'] ?? null) ? strtolower($manifest['gitHead']) : null;
            }

            $candidate = $candidateByName[$name] ?? null;
            if ($candidate !== null) {
                // A candidate's commit is only as good as the tarball it came in.
                $reference = ($record['integrity'] ?? null) === ($candidate['integrity'] ?? false) ? strtolower((string) $candidate['commit']) : null;
            }

            $repository = $manifest['repository'] ?? null;
            $url = is_array($repository) ? (string) ($repository['url'] ?? '') : (string) $repository;
            $entry = self::entry(self::repoFor($name, 'npm', $url), $name, 'npm', isset($record['version']) ? (string) $record['version'] : null, $reference);

            if (! isset($loadedSet[$name])) {
                $idle[] = $entry;

                continue;
            }

            if ($manifest === null) {
                throw new RuntimeException("{$name} loaded, and package-lock.json names it, but node_modules holds no {$name}. The run measured code the lockfile does not describe.");
            }
            if ((string) ($manifest['version'] ?? '') !== (string) ($record['version'] ?? '')) {
                throw new RuntimeException("{$name} loaded at {$manifest['version']}, but package-lock.json names ".($record['version'] ?? '?').'. The run measured code the lockfile does not describe.');
            }
            if ($candidate !== null && $reference === null) {
                throw new RuntimeException("{$name} is installed as a candidate, but the locked tarball's integrity is not the one lab-candidates.json recorded for commit {$candidate['commit']}.");
            }
            $used[] = $entry;
        }

        $starter = self::starterOf($dir, $candidateByName);
        if ($starter !== null) {
            isset($loadedSet[$starter['name']]) ? $used[] = $starter : $idle[] = $starter;
        }

        return ['used' => self::unique($used), 'installed_not_loaded' => self::unique($idle)];
    }

    /**
     * What a Python process EXERCISED in judged requests, with versioned
     * function/source/RECORD evidence. Installed and imported distributions
     * remain diagnostic facts; setup and exception registration earn no credit.
     *
     * First-party is a distribution installed from a Particle-Academy GitHub
     * repo (PEP 610 `url`), or one the lab knows by name. Its commit is the
     * PEP 610 `vcs_info.commit_id`; a registry install has none and is
     * recorded with a null reference, so it covers but cannot certify.
     * Third-party frameworks (fastapi, starlette, ...) are not credited.
     *
     * @param  array<string,mixed>|null  $report
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function fromPythonReport(?array $report): array
    {
        if ($report === null) {
            return [];
        }
        $executed = PythonBehaviourReport::executed($report);
        $known = [];
        foreach ([...CertifiedPackages::all(), ...SidecarPackages::all()] as $entry) {
            if ($entry['ecosystem'] === 'pypi') {
                $known[strtolower($entry['name'])] = true;
            }
        }

        $out = [];
        foreach ($executed as $d) {
            if (! is_array($d) || ! is_string($d['name'] ?? null)) {
                continue;
            }
            $name = strtolower($d['name']);
            $url = is_string($d['url'] ?? null) ? $d['url'] : null;
            $ours = $url !== null && preg_match('#github\.com[/:]particle-academy/#i', $url) === 1;
            if (! $ours && ! isset($known[$name])) {
                continue;
            }
            $repo = SidecarPackages::repoOf($name, 'pypi');
            $out[] = self::entry($ours ? self::repoFor($name, 'pypi', $url) : ($repo ?? self::repoFor($name, 'pypi', null)), $name, 'pypi',
                is_string($d['version'] ?? null) ? $d['version'] : null, $ours && is_string($d['commit'] ?? null) ? $d['commit'] : null);
        }

        return self::unique($out);
    }

    /**
     * Verify installed identities for first-party npm names admitted by a caller.
     * This lookup does not itself prove execution: measured fixtures supply V8
     * evidence, while an ordinary engine/writer probe additionally needs its
     * lane's completed native operation before its root alone can count.
     *
     * A lab candidate packed from a commit (`lab:install-candidate`, recorded
     * with its tarball's integrity) is installed without touching
     * package.json, so its record is in node_modules/.package-lock.json. It is
     * credited at the candidate's commit only while that integrity is the one
     * recorded, and fails closed when it is not: the run would have measured
     * code the candidate record does not describe.
     *
     * @param  list<string>  $loaded  npm package names whose code ran
     * @param  array<string, array<string,mixed>>  $candidates  the lab's candidate state
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function fromLabNpm(string $base, array $loaded, array $candidates): array
    {
        return self::fromLabNpmAt($base, $loaded, $candidates, []);
    }

    /** Resolve measured physical copies without changing existing lookup call shapes. */
    public static function fromLabNpmAt(string $base, array $loaded, array $candidates, array $locations): array
    {
        $read = static fn (string $f): array => is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        $lock = $read($base.'/package-lock.json')['packages'] ?? [];
        $hidden = $read($base.'/node_modules/.package-lock.json')['packages'] ?? [];
        $byName = [];
        foreach ($candidates as $repo => $c) {
            if (is_array($c) && ($c['ecosystem'] ?? null) === 'npm' && is_string($c['name'] ?? null)) {
                $byName[strtolower($c['name'])] = ['repo' => (string) $repo] + $c;
            }
        }

        $out = [];
        foreach (array_unique(array_map('strtolower', $loaded)) as $name) {
            if (! str_starts_with($name, '@particle-academy/')) {
                continue;
            }
            $location = $locations[$name] ?? 'node_modules/'.$name;
            if (array_key_exists($name, $locations) && (! is_string($location) || str_contains($location, '..') || str_contains($location, '\\')
                || ! str_starts_with($location, 'node_modules/') || ! str_ends_with($location, '/'.$name)
                || (new SafePaths($base.'/node_modules'))->contained($base.'/'.$location) === null)) {
                throw new RuntimeException('A measured Node package location escaped its retained environment.');
            }
            $record = $lock[$location] ?? $hidden[$location] ?? null;
            $manifest = $read($base.'/'.$location.'/package.json');
            if (! is_array($record) || $manifest === []) {
                throw new RuntimeException("{$name} ran, but the lab's lockfiles or node_modules do not hold it. The run measured code nothing describes.");
            }
            if ((array_key_exists($name, $locations) && ($manifest['name'] ?? null) !== $name)
                || (string) ($manifest['version'] ?? '') !== (string) ($record['version'] ?? '')) {
                throw new RuntimeException("{$name} ran at {$manifest['version']}, but the lockfile names ".($record['version'] ?? '?').'.');
            }

            // A selected top-level artifact never labels a different nested copy.
            $candidate = $location === 'node_modules/'.$name ? ($byName[$name] ?? null) : null;
            if ($candidate !== null && is_string($candidate['integrity'] ?? null)) {
                if (($record['integrity'] ?? null) !== $candidate['integrity']) {
                    throw new RuntimeException("{$name} is installed as a candidate, but the installed tarball's integrity is not the one recorded for commit {$candidate['commit']}.");
                }
                $reference = (string) $candidate['commit'];
            } else {
                $resolved = (string) ($record['resolved'] ?? '');
                $hash = strrpos($resolved, '#');
                $reference = $hash === false ? null : substr($resolved, $hash + 1);
                if ($reference === null || preg_match(self::SHA, strtolower($reference)) !== 1) {
                    $reference = is_string($manifest['gitHead'] ?? null) ? $manifest['gitHead'] : null;
                }
            }

            $repository = $manifest['repository'] ?? null;
            $url = is_array($repository) ? (string) ($repository['url'] ?? '') : (string) $repository;
            $out[] = self::entry($candidate['repo'] ?? self::repoFor($name, 'npm', $url), $name, 'npm', (string) $record['version'], $reference);
        }

        return self::unique($out);
    }

    /**
     * The starter kit a kit host was BUILT from (`.kit-host.json` starter_commit,
     * written by the build at the commit it archived), or null when the project
     * is not a kit host made from the starter kit.
     *
     * Fails closed when the host's recorded starter-kit candidate names another
     * commit: the run would have measured a starter the record does not describe.
     *
     * @param  array<string, array<string,mixed>>  $candidateByName
     * @return array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}|null
     */
    private static function starterOf(string $dir, array $candidateByName): ?array
    {
        $info = is_file($dir.'/.kit-host.json') ? json_decode((string) file_get_contents($dir.'/.kit-host.json'), true) : null;
        $composer = is_file($dir.'/composer.json') ? (json_decode((string) file_get_contents($dir.'/composer.json'), true) ?: []) : [];
        if (! is_array($info) || ! is_string($info['starter_commit'] ?? null)
            || strtolower((string) ($composer['name'] ?? '')) !== KitSiteHost::STARTER_NAME) {
            return null;
        }

        $commit = strtolower($info['starter_commit']);
        $candidate = $candidateByName[KitSiteHost::STARTER_NAME] ?? null;
        if ($candidate !== null && strtolower((string) ($candidate['commit'] ?? '')) !== $commit) {
            throw new RuntimeException(KitSiteHost::STARTER_REPO.' is installed as a candidate at '.($candidate['commit'] ?? '?')
                ." but the host was built from {$commit}. The run measured a starter kit the candidate record does not describe.");
        }

        return self::entry(KitSiteHost::STARTER_REPO, KitSiteHost::STARTER_NAME, 'packagist',
            is_string($info['starter_version'] ?? null) ? $info['starter_version'] : null, $commit);
    }

    /**
     * The packages a lane used: its recorded `used` column, or, for a lane
     * recorded before that existed (or whose derivation failed), the stack
     * entries that named a package and a commit.
     *
     * @param  mixed  $used  the decoded `lab_lanes.used` value
     * @param  array<string,mixed>  $stack
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function ofLane(mixed $used, array $stack, string $builder): array
    {
        if (is_array($used) && array_is_list($used)) {
            return array_values(array_filter($used, 'is_array'));
        }

        $legacy = [];
        foreach (['writer', 'engine', 'tools', 'builder', 'capturer', 'harness'] as $key) {
            $part = $stack[$key] ?? null;
            if (! is_array($part) || ! is_string($part['name'] ?? null)) {
                continue;
            }
            if (($part['provenance'] ?? null) === 'identity-only') {
                continue;
            }
            if (in_array($part['provenance'] ?? null, ['flow-attempt-unmeasured', 'flow-v8-executed'], true)) {
                // A failed collection cannot regain execution credit from a name.
                continue;
            }
            if (($part['provenance'] ?? null) === 'root-probe') {
                if (($root = self::completedProbeRoot($part)) !== null) {
                    $legacy[] = $root;
                }

                continue;
            }
            // The guide snapshot names charlotte on every sites lane; only a
            // model-built lane ever called it.
            if (in_array($key, ['builder', 'tools'], true) && $builder !== 'model') {
                continue;
            }
            $name = $part['name'];
            $ecosystem = str_starts_with($name, '@') ? 'npm' : (str_contains($name, '/') ? 'packagist' : 'pypi');
            $legacy[] = self::entry(self::repoFor($name, $ecosystem, null), $name, $ecosystem, $part['version'] ?? null, $part['reference'] ?? null);
        }

        return $legacy;
    }

    /** Root-only compatibility credit, conditional on this lane's native operation. */
    public static function completedProbeRoot(array $probe): ?array
    {
        $roots = $probe['used_packages'] ?? null;
        $operation = $probe['root_execution'] ?? null;
        $binding = $probe['root_binding'] ?? null;
        if (($probe['provenance'] ?? null) !== 'root-probe' || ! is_array($roots) || ! array_is_list($roots) || count($roots) !== 1
            || ! is_array($roots[0]) || ! is_array($operation) || ! is_string($binding) || preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1
            || ($operation['schema'] ?? null) !== 'node-root-operation-v1' || ($operation['binding'] ?? null) !== $binding
            || ! is_int($probe['lane_id'] ?? null) || $probe['lane_id'] < 1 || ($operation['lane_id'] ?? null) !== $probe['lane_id']
            || ! in_array($operation['operation'] ?? null, ['run', 'write'], true) || ($operation['root'] ?? null) !== $roots[0]) {
            return null;
        }
        $root = $roots[0];
        $package = is_string($root['repo'] ?? null) ? LaneNpmPackages::find($root['repo']) : null;
        if ($package === null || ($root['ecosystem'] ?? null) !== 'npm' || ($root['name'] ?? null) !== $package['name']
            || ($root['name'] ?? null) !== ($probe['name'] ?? null) || ($root['version'] ?? null) !== ($probe['version'] ?? null)
            || ($root['reference'] ?? null) !== ($probe['reference'] ?? null)
            || ($operation['operation'] === 'run') !== ($root['repo'] === 'fancy-flow')) {
            return null;
        }

        return $root;
    }

    // ------------------------------------------------------------- closures

    /**
     * @param  list<array<string,mixed>>  $packages  composer package records
     * @param  list<string>  $roots
     * @return list<array<string,mixed>>
     */
    public static function composerClosure(array $packages, array $roots): array
    {
        $byName = [];
        foreach ($packages as $p) {
            $byName[strtolower((string) ($p['name'] ?? ''))] = $p;
        }

        $out = [];
        $queue = array_map('strtolower', $roots);
        $seen = [];

        while ($queue !== []) {
            $name = array_shift($queue);
            if (isset($seen[$name]) || ! self::firstPartyComposer($name) || ! isset($byName[$name])) {
                continue;
            }
            $seen[$name] = true;
            $p = $byName[$name];

            $out[] = self::entry(
                self::repoFor($name, 'packagist', (string) ($p['source']['url'] ?? '')),
                $name,
                'packagist',
                isset($p['version']) ? (string) $p['version'] : null,
                isset($p['source']['reference']) ? (string) $p['source']['reference'] : null,
            );

            foreach (array_keys($p['require'] ?? []) as $dep) {
                $queue[] = strtolower((string) $dep);
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $roots  npm package names
     * @return list<array<string,mixed>>
     */
    public static function npmClosure(string $dir, array $roots): array
    {
        if ($roots === [] || ! is_file($dir.'/package-lock.json')) {
            return [];
        }

        $lock = json_decode((string) file_get_contents($dir.'/package-lock.json'), true) ?: [];
        $packages = $lock['packages'] ?? [];
        $out = [];
        $queue = $roots;
        $seen = [];

        while ($queue !== []) {
            $name = array_shift($queue);
            if (isset($seen[$name]) || ! str_starts_with($name, '@particle-academy/')) {
                continue;
            }
            $seen[$name] = true;
            $record = $packages['node_modules/'.$name] ?? null;
            if (! is_array($record)) {
                continue;
            }

            $manifest = is_file($dir.'/node_modules/'.$name.'/package.json')
                ? (json_decode((string) file_get_contents($dir.'/node_modules/'.$name.'/package.json'), true) ?: [])
                : [];

            $resolved = (string) ($record['resolved'] ?? '');
            $hash = strrpos($resolved, '#');
            $reference = $hash === false ? null : strtolower(substr($resolved, $hash + 1));
            if ($reference === null || preg_match(self::SHA, $reference) !== 1) {
                $reference = is_string($manifest['gitHead'] ?? null) ? strtolower($manifest['gitHead']) : null;
            }

            $repository = $manifest['repository'] ?? null;
            $url = is_array($repository) ? (string) ($repository['url'] ?? '') : (string) $repository;

            $out[] = self::entry(self::repoFor($name, 'npm', $url), $name, 'npm',
                isset($record['version']) ? (string) $record['version'] : null, $reference);

            foreach ([...array_keys($record['dependencies'] ?? []), ...array_keys($record['peerDependencies'] ?? [])] as $dep) {
                $queue[] = (string) $dep;
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $roots  crate names
     * @return list<array<string,mixed>>
     */
    public static function cargoClosure(string $lockPath, array $roots): array
    {
        if (! is_file($lockPath)) {
            return [];
        }

        $crates = [];
        foreach (explode('[[package]]', (string) file_get_contents($lockPath)) as $block) {
            if (preg_match('/^name = "([^"]+)"/m', $block, $n) !== 1) {
                continue;
            }
            preg_match('/^version = "([^"]+)"/m', $block, $v);
            preg_match('/^source = "([^"]+)"/m', $block, $s);
            preg_match('/^dependencies = \[(.*?)\]/ms', $block, $d);
            $crates[$n[1]] = [
                'version' => $v[1] ?? null,
                'source' => $s[1] ?? '',
                'deps' => isset($d[1]) && preg_match_all('/"([^" ]+)/', $d[1], $dm) > 0 ? $dm[1] : [],
            ];
        }

        $out = [];
        $queue = $roots;
        $seen = [];

        while ($queue !== []) {
            $name = array_shift($queue);
            $crate = $crates[$name] ?? null;
            if (isset($seen[$name]) || $crate === null || ! str_contains(strtolower($crate['source']), 'github.com/particle-academy/')) {
                continue;
            }
            $seen[$name] = true;

            $url = strtok(substr($crate['source'], 4), '?#') ?: '';
            $hash = strrpos($crate['source'], '#');
            $out[] = self::entry(self::repoFor($name, 'crates', $url), $name, 'crates', $crate['version'],
                $hash === false ? null : substr($crate['source'], $hash + 1));

            foreach ($crate['deps'] as $dep) {
                $queue[] = $dep;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------- helpers

    /** @return list<array<string,mixed>> */
    private static function installedComposer(string $base): array
    {
        $file = $base.'/vendor/composer/installed.json';
        $json = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        return $json['packages'] ?? $json;
    }

    /** The GitHub repo a package is published from. */
    public static function repoFor(string $name, string $ecosystem, ?string $url): string
    {
        if ($url !== null && preg_match('#github\.com[/:]particle-academy/([A-Za-z0-9._-]+?)(?:\.git)?/?$#i', trim($url), $m) === 1) {
            return strtolower($m[1]);
        }

        foreach (CertifiedPackages::all() as $repo => $entry) {
            if ($entry['name'] === $name && $entry['ecosystem'] === $ecosystem) {
                return $repo;
            }
        }

        return strtolower(basename($name));
    }

    private static function firstPartyComposer(string $name): bool
    {
        return str_starts_with($name, 'particle-academy/');
    }

    /** @return array{repo:string, name:string, ecosystem:string, version:?string, reference:?string} */
    private static function entry(string $repo, string $name, string $ecosystem, ?string $version, ?string $reference): array
    {
        $reference = $reference === null ? null : strtolower($reference);

        return [
            'repo' => $repo,
            'name' => $name,
            'ecosystem' => $ecosystem,
            'version' => $version,
            'reference' => $reference !== null && preg_match(self::SHA, $reference) === 1 ? $reference : null,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @return list<array<string,mixed>>
     */
    private static function unique(array $entries): array
    {
        $out = [];
        foreach ($entries as $e) {
            $out[$e['ecosystem'].':'.$e['name']] ??= $e;
        }
        ksort($out);

        return array_values($out);
    }
}
