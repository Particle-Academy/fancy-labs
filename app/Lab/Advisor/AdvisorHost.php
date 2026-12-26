<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use App\Lab\Certify\SourceGit;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\StarterArchive;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A committed showcase snapshot; never boots or changes the running showcase. */
class AdvisorHost
{
    public function __construct(private readonly ?string $repo = null, private readonly ?string $root = null) {}

    /** @return array<string,array<int,string>> */
    public static function buildCommands(string $repo, string $commit, string $dir): array
    {
        return ['archive' => StarterArchive::command($repo, $commit, $dir.'/source.tar', self::environment($dir, false)),
            'install' => [(string) config('lab.kit_site.composer', 'composer'), 'install', '--no-interaction', '--prefer-dist', '--no-dev', '--no-scripts', '--no-plugins']];
    }

    /** No provider key enters an offline host. Paid additions must be explicit. */
    public static function environment(string $runDir, bool $paid, array $paidValues = []): array
    {
        if (! $paid && $paidValues !== []) {
            throw new RuntimeException('Offline advisor host cannot accept provider or broker credentials.');
        }

        return KitProcessEnv::make($runDir.'/host.sqlite', [
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'APP_DEBUG' => 'false',
            // Provider failures must not serialize request credentials in app logs.
            // Quotes preserve the channel name through Laravel's env null coercion.
            'LOG_CHANNEL' => '"null"',
            'APP_CONFIG_CACHE' => $runDir.'/config-cache.php', 'APP_SERVICES_CACHE' => $runDir.'/services.php',
            'APP_PACKAGES_CACHE' => $runDir.'/packages.php', 'VIEW_COMPILED_PATH' => $runDir.'/storage/framework/views',
            'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
            'INERTIA_SSR_ENABLED' => 'false', 'ADVISOR_ENABLED' => 'true',
            'ADVISOR_MONTHLY_BUDGET_USD' => '5', 'ADVISOR_MODEL' => 'claude-sonnet-5-5',
            // The chat title is a separate model call. It is outside this test's
            // approved turns, and it bypasses the lab's per-call budget account.
            'ADVISOR_TITLE_ENABLED' => 'false',
            'ADVISOR_LAB_RUN_DIR' => $runDir, 'ADVISOR_LAB_MODE' => $paid ? 'paid' : 'offline',
            ...$paidValues,
        ]);
    }

    /** @return array{dir:string,commit:string,key:string} */
    public function ensure(?callable $say = null, array $selection = []): array
    {
        $say ??= static fn (string $message) => null;
        $repo = $this->repo ?? (string) config('advisor_lab.showcase_repo');
        $root = rtrim($this->root ?? (string) config('advisor_lab.root'), '/\\');
        $git = new SourceGit($repo);
        $head = new Process($git->command(['rev-parse', 'HEAD']), $git->root(),
            $git->environment() + self::environment($root, false));
        $head->mustRun();
        $commit = trim($head->getOutput());
        if (preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
            throw new RuntimeException('Cannot resolve the showcase dev HEAD.');
        }
        $candidates = AdvisorCandidates::selected(array_keys($selection));
        foreach ($selection as $name => $expected) {
            if ($candidates[$name]['commit'] !== $expected) {
                throw new RuntimeException("Advisor candidate {$name} changed after this run selected {$expected}; paid execution refused.");
            }
        }
        File::ensureDirectoryExists($root.'/hosts');
        $lock = fopen($root.'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the advisor host build.');
        }
        try {
            $candidates = AdvisorCandidates::snapshot($candidates, $root.'/candidates');
            $key = self::cacheKey($commit, $candidates);
            $dir = $root.'/hosts/'.$key;
            if (is_file($dir.'/.advisor-host.json')) {
                $info = json_decode((string) file_get_contents($dir.'/.advisor-host.json'), true, flags: JSON_THROW_ON_ERROR);
                if (($info['commit'] ?? null) !== $commit || ! is_file($dir.'/vendor/autoload.php')) {
                    throw new RuntimeException('Advisor host marker/dependencies do not match.');
                }
                if (($info['candidates'] ?? []) !== $candidates) {
                    throw new RuntimeException('Advisor host selected candidates do not match its cache identity.');
                }
                AdvisorProvenance::installed($dir);

                return $info;
            }
            if (is_dir($dir)) {
                throw new RuntimeException('Unfinished advisor host retained; inspect its build.log before rebuilding.');
            }
            File::ensureDirectoryExists($dir);
            $env = self::environment($dir, false);
            File::put($dir.'/host.sqlite', '');
            $commands = self::buildCommands($repo, $commit, $dir);
            $commands = ['archive' => $commands['archive'], 'extract' => ['tar', '-xf', $dir.'/source.tar', '-C', $dir], 'install' => $commands['install']];
            $expectedManifest = null;
            $baseline = null;
            $audit = null;
            foreach ($commands as $name => $command) {
                if ($name === 'install' && $candidates !== []) {
                    $baseline = json_decode(File::get($dir.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
                    foreach ($candidates as $candidate) {
                        if (! in_array($candidate['name'], array_column($baseline['packages'] ?? [], 'name'), true)) {
                            throw new RuntimeException('Requested advisor candidate '.$candidate['name'].' is not in the showcase runtime lock.');
                        }
                    }
                    File::copy($dir.'/composer.lock', $dir.'/showcase-composer.lock');
                    $say('advisor host: audit original showcase lock');
                    $audit = $this->audit($dir);
                    $expectedManifest = $this->candidateManifest($dir, $candidates);
                    $command = [(string) config('lab.kit_site.composer', 'composer'), 'update', ...array_column($candidates, 'name'),
                        '--minimal-changes', '--no-install', '--no-interaction', '--prefer-dist', '--no-dev', '--no-scripts', '--no-plugins'];
                }
                $say('advisor host: '.$name);
                $childEnvironment = $name === 'archive' ? StarterArchive::environment($repo) + $env : $env;
                $process = new Process($command, $dir, $childEnvironment, null, (int) config('advisor_lab.build_timeout', 300));
                $process->run();
                File::append($dir.'/build.log', "\n### {$name}\n".$process->getOutput().$process->getErrorOutput());
                if ($name === 'install' && $candidates !== [] && $process->getExitCode() === 2) {
                    // Try the exact existing dependency set first. Expand only on
                    // a dependency-solving refusal; the diff policy still has
                    // to prove every non-candidate movement before installation.
                    $say('advisor host: resolve required candidate dependencies');
                    $process = new Process([...$command, '--with-all-dependencies'], $dir, $childEnvironment, null, (int) config('advisor_lab.build_timeout', 300));
                    $process->run();
                    File::append($dir.'/build.log', "\n### resolve-required-dependencies\n".$process->getOutput().$process->getErrorOutput());
                }
                if (! $process->isSuccessful()) {
                    throw new RuntimeException('Advisor host '.$name.' failed for '.implode(', ', array_column($candidates, 'name')).'; showcase constraints were not loosened: '
                        .trim(substr($process->getErrorOutput() ?: $process->getOutput(), -max(1, (int) config('advisor_lab.build_error_bytes', 1800)))).'; see '.$dir.'/build.log');
                }
            }
            if ($expectedManifest !== null && json_decode(File::get($dir.'/composer.json'), true, flags: JSON_THROW_ON_ERROR) !== $expectedManifest) {
                throw new RuntimeException('Advisor Composer changed the showcase manifest or constraints; paid execution refused.');
            }
            $info = ['dir' => $dir, 'commit' => $commit, 'key' => $key];
            if ($candidates !== []) {
                $info['candidates'] = $candidates;
                $info['manifest_sha256'] = hash_file('sha256', $dir.'/composer.json');
                $diff = AdvisorLockChanges::verify($baseline, json_decode(File::get($dir.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR), $candidates,
                    fn (string $name, ?array $old, array $ids): bool => $this->requiresChange($dir, $candidates, $name, $old, $ids), $audit['advisories']);
                File::put($dir.'/advisor-lock-diff.json', json_encode($diff, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $info['showcase_lock_sha256'] = hash_file('sha256', $dir.'/showcase-composer.lock');
                $info['derived_lock_sha256'] = hash_file('sha256', $dir.'/composer.lock');
                $info['lock_diff_sha256'] = hash_file('sha256', $dir.'/advisor-lock-diff.json');
                $info['showcase_audit_sha256'] = hash_file('sha256', $dir.'/advisor-showcase-audit.json');
                $say('advisor host: install verified lock');
                $install = new Process(self::buildCommands($repo, $commit, $dir)['install'], $dir, $env, null, (int) config('advisor_lab.build_timeout', 300));
                $install->run();
                File::append($dir.'/build.log', "\n### install-verified-lock\n".$install->getOutput().$install->getErrorOutput());
                if (! $install->isSuccessful()) {
                    throw new RuntimeException('Advisor verified-lock install failed; see '.$dir.'/build.log.');
                }
            }
            File::put($dir.'/.advisor-host.json', json_encode($info, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            AdvisorProvenance::installed($dir);

            return $info;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function cacheKey(string $commit, array $candidates): string
    {
        return AdvisorProvenance::cacheKey($commit, $candidates);
    }

    /** Audit the archived baseline before any candidate changes; never change advisory policy. */
    private function audit(string $dir): array
    {
        $process = new Process([(string) config('lab.kit_site.composer', 'composer'), 'audit', '--locked', '--no-dev', '--format=json',
            '--no-interaction', '--no-scripts', '--no-plugins'], $dir, self::environment($dir, false), null, (int) config('advisor_lab.build_timeout', 300));
        $process->run();
        File::put($dir.'/showcase-audit.log', $process->getOutput().$process->getErrorOutput());
        $result = json_decode($process->getOutput(), true);
        if (! in_array($process->getExitCode(), [0, 1, 2, 3], true) || ! is_array($result) || ! is_array($result['advisories'] ?? null)
            || (($process->getExitCode() & 1) === 1) !== ($result['advisories'] !== [])) {
            throw new RuntimeException('Cannot audit the original showcase lock; see '.$dir.'/showcase-audit.log. Paid execution refused.');
        }
        $advisories = [];
        foreach ($result['advisories'] as $name => $entries) {
            if (! is_string($name) || ! is_array($entries) || $entries === []) {
                throw new RuntimeException('Invalid original audit package evidence. Paid execution refused.');
            }
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    throw new RuntimeException('Invalid original audit entry. Paid execution refused.');
                }
                $id = $entry['advisoryId'] ?? null;
                if (($entry['packageName'] ?? null) !== $name || ! is_string($id) || preg_match('/^(?:PKSA|GHSA|CVE)-[a-zA-Z0-9-]+$/D', $id) !== 1) {
                    throw new RuntimeException('Invalid original audit advisory evidence for '.$name.'. Paid execution refused.');
                }
                $advisories[$name][] = $id;
            }
            $advisories[$name] = array_values(array_unique($advisories[$name] ?? []));
            sort($advisories[$name]);
        }
        ksort($advisories);
        $receipt = ['native_exit' => $process->getExitCode(), 'locked_sha256' => hash_file('sha256', $dir.'/showcase-composer.lock'),
            'advisories' => $advisories, 'log_sha256' => hash_file('sha256', $dir.'/showcase-audit.log')];
        File::put($dir.'/advisor-showcase-audit.json', json_encode($receipt, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $receipt;
    }

    /** Probe only in a private solver directory; never change the runnable host or its constraints. */
    private function requiresChange(string $dir, array $candidates, string $name, ?array $old, array $advisoryIds = []): bool
    {
        $probe = $dir.'/lock-proofs/'.hash('sha256', $name);
        File::ensureDirectoryExists($probe);
        $manifest = json_decode(File::get($dir.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($old === null) {
            $manifest['conflict'][$name] = '*';
        } else {
            $manifest['repositories'] = self::prependRepositories(['advisor-original-state' => ['type' => 'package', 'package' => $old]], $manifest['repositories'] ?? []);
            $manifest['require'][$name] = ($manifest['require'][$name] ?? '*').','.$old['version'];
        }
        File::put($probe.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        File::copy($dir.'/composer.lock', $probe.'/composer.lock');
        $command = [(string) config('lab.kit_site.composer', 'composer'), 'update', ...array_values(array_unique([...array_column($candidates, 'name'), $name])),
            '--minimal-changes', '--with-all-dependencies', '--dry-run', '--no-install', '--no-audit', '--no-interaction', '--no-dev', '--no-scripts', '--no-plugins'];
        $process = new Process($command, $probe, self::environment($probe, false), null, (int) config('advisor_lab.build_timeout', 300));
        $process->run();
        $output = $process->getOutput().$process->getErrorOutput();
        preg_match_all('/(?:affected by|blocked by) security advisories\s*\(([^)]*)\)/i', $output, $blocks);
        $blocked = $advisoryIds !== [] && array_any($blocks[1], static fn (string $identifiers): bool => array_any($advisoryIds,
            static fn (string $id): bool => preg_match('/(?<![a-zA-Z0-9-])'.preg_quote($id, '/').'(?![a-zA-Z0-9-])/', $identifiers) === 1));
        File::put($probe.'/solve.log', $output);
        File::put($probe.'/solve.json', json_encode(['package' => $name, 'original' => $old,
            'native_exit' => $process->getExitCode(), 'manifest_sha256' => hash_file('sha256', $probe.'/composer.json'),
            'log_sha256' => hash_file('sha256', $probe.'/solve.log'), 'dry_run' => true, 'scripts' => false, 'plugins' => false,
            'advisory_ids' => $advisoryIds, 'advisory_block' => $blocked], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if ($process->isSuccessful()) {
            return false;
        }
        if ($process->getExitCode() !== 2 || ! str_contains($output, 'Your requirements could not be resolved to an installable set of packages')) {
            throw new RuntimeException('Cannot prove the advisor needs a lock change for '.$name.'; see '.$probe.'/solve.log. Paid execution refused.');
        }

        return $advisoryIds === [] || $blocked;
    }

    private function candidateManifest(string $dir, array $candidates): array
    {
        $manifest = json_decode(File::get($dir.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $repositories = [];
        foreach ($candidates as $repo => $record) {
            $package = json_decode(File::get($record['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            unset($package['source']);
            $package['version'] = $record['version'];
            $package['dist'] = ['type' => 'path', 'url' => $record['path'], 'reference' => $record['commit']];
            $package['transport-options'] = ['symlink' => false];
            $repositories['advisor-'.$repo] = ['type' => 'package', 'package' => $package];
        }
        $manifest['repositories'] = self::prependRepositories($repositories, $manifest['repositories'] ?? []);
        File::put($dir.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        File::put($dir.'/lab-candidates.json', json_encode($candidates, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $manifest;
    }

    /** Named list entries and list-form Packagist disables are invalid if converted to an object. */
    private static function prependRepositories(array $added, array $existing): array
    {
        return array_is_list($existing) ? [...array_values($added), ...$existing] : $added + $existing;
    }
}
