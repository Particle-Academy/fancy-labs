<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * One provider's PHP host for the `git-adapter` benchmark: a bare Composer
 * project with that provider's adapter candidate (fancy-git-<provider>-php)
 * required from a path repository, plus the fancy-git-php candidate when one is
 * installed (otherwise the core release the adapter resolves), and every
 * third-party dependency exactly as `composer require` resolves it for a
 * consumer (Guzzle; knplabs/github-api for GitHub). No framework: the driver
 * (lanes/git-adapter/drive.php) loads only the host's own autoloader.
 *
 * Keyed on the provider and the candidates' commits; built once under a lock
 * into a `.building` directory moved into place only when complete.
 */
class GitAdapterHost
{
    private const FORMAT = 1;

    /** The branch a candidate stands in for, aliased to its release version. */
    public const VERSION = 'dev-main';

    public const MARKER = '.git-adapter-host.json';

    /** @param array<string,mixed> $candidate */
    public static function requireConstraint(array $candidate): string
    {
        $version = $candidate['version'] ?? null;

        return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? self::VERSION." as {$version}" : self::VERSION;
    }

    public function __construct(private readonly string $provider, private readonly ?string $root = null)
    {
        if (! in_array($provider, GitAdapterPackages::PROVIDERS, true)) {
            throw new RuntimeException("No git-adapter provider {$provider}.");
        }
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.git_adapter.root'), '/\\');
    }

    /** @return array<string, array<string,mixed>> the installed host-path candidates this host takes, by repo */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach (GitAdapterPackages::reposFor($this->provider, 'host') as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'host-path' && is_string($c['path'] ?? null)) {
                $out[$repo] = $c;
            }
        }

        return $out;
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $out = [];
        foreach ($this->candidates() as $repo => $c) {
            $out[$repo] = ['name' => (string) $c['name'], 'kind' => 'composer', 'commit' => strtolower((string) $c['commit']), 'path' => (string) $c['path']];
        }

        return $out;
    }

    public function key(): string
    {
        return $this->provider.'-'.substr(hash('sha256', (string) json_encode([
            'format' => self::FORMAT,
            'provider' => $this->provider,
            'candidates' => $this->labCandidatesRecord(),
        ])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/hosts/'.$this->key();
    }

    /** @return array<string,mixed> the host record plus `dir` and `built_now` */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        $adapter = GitAdapterPackages::adapter($this->provider, 'host');
        if (! isset($this->candidates()[$adapter])) {
            throw new RuntimeException("No {$adapter} candidate is installed: run `php artisan lab:install-candidate {$adapter} <sha>`.");
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/host-'.$this->provider.'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the git-adapter host build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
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
        $records = $this->labCandidatesRecord();
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        $env = KitProcessEnv::make($tmp.'/unused.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $timings = [];

        $step = function (string $name, array $command) use (&$timings, $tmp, $env, $say): void {
            $say("git-adapter {$this->provider} host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, $env, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        File::put($tmp.'/composer.json', json_encode([
            'name' => 'flabs/git-adapter-'.$this->provider.'-host',
            'description' => "The git-adapter benchmark's {$this->provider} host: a consumer of the fancy-git {$this->provider} adapter.",
            'type' => 'project',
            'require' => new \stdClass,
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            // php-http/discovery ships a Composer plugin; a consumer who has not
            // allowed it gets discovery's runtime lookup, which is what runs here.
            'config' => ['allow-plugins' => ['php-http/discovery' => false]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $require = [];
        foreach ($records as $repo => $record) {
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
                'options' => ['symlink' => false, 'versions' => [$record['name'] => self::VERSION]]], JSON_UNESCAPED_SLASHES);
            $step("candidate repository {$repo}", [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository]);
            $require[] = $record['name'].':'.self::requireConstraint($this->candidates()[$repo] ?? []);
        }
        $step('require', [$composer, 'require', '--no-interaction', '--no-progress', '--with-all-dependencies', ...$require]);
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $info = [
            'key' => basename($dir),
            'provider' => $this->provider,
            'candidates' => array_map(static fn (array $r): array => ['name' => $r['name'], 'commit' => $r['commit']], $records),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the git-adapter host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/'.$this->provider.'-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
