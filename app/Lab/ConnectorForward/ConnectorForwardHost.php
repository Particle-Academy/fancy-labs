<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The PHP Inbox host of the `connector-forward` benchmark: a bare Composer
 * project that requires the fancy-connector-core candidate tree through a
 * `path` repository, plus the half a consumer writes, the committed overlay
 * lanes/connector-forward/host/php (an Inbox that receives inbound mail, calls
 * Forward::parse, applies the host's trust policy and stores the sender in its
 * own SQLite file). The overlay is autoloaded as `LabInbox\`.
 *
 * No framework: fancy-connector-core requires only PHP. Keyed on the
 * candidate's commit and the overlay's bytes; built once under a lock into a
 * `.building` directory moved into place only when complete.
 */
class ConnectorForwardHost
{
    private const FORMAT = 1;

    public const VERSION = 'dev-main';

    public const MARKER = '.connector-forward-host.json';

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.connector_forward.root'), '/\\');
    }

    public static function overlay(): string
    {
        return base_path('lanes/connector-forward/host/php');
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $c = ConnectorForwardPackages::candidate();

        return $c === null ? [] : [ConnectorForwardPackages::REPO => ['name' => $c['name'], 'kind' => 'composer', 'commit' => $c['commit'], 'path' => $c['path']]];
    }

    public function key(): string
    {
        return 'host-'.substr(hash('sha256', (string) json_encode([
            'format' => self::FORMAT,
            'candidates' => $this->labCandidatesRecord(),
            'overlay' => ConnectorForwardPackages::overlayHash(self::overlay()),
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
        if (ConnectorForwardPackages::candidate() === null) {
            throw new RuntimeException(ConnectorForwardPackages::missing());
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/host.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the connector-forward host build lock.');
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
        $candidate = ConnectorForwardPackages::candidate() ?? throw new RuntimeException(ConnectorForwardPackages::missing());
        $records = $this->labCandidatesRecord();
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        $env = KitProcessEnv::make($tmp.'/unused.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $timings = [];

        $step = function (string $name, array $command) use (&$timings, $tmp, $env, $say): void {
            $say("connector-forward host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, $env, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        // The consumer's half first, so the host's autoloader knows it.
        File::copyDirectory(self::overlay(), $tmp.'/app');
        File::put($tmp.'/composer.json', json_encode([
            'name' => 'flabs/connector-forward-host',
            'description' => "The connector-forward benchmark's Inbox host: a consumer of fancy-connector-core's forward parser.",
            'type' => 'project',
            'require' => new \stdClass,
            'autoload' => ['psr-4' => ['LabInbox\\' => 'app/']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $record = $records[ConnectorForwardPackages::REPO];
        $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
            'options' => ['symlink' => false, 'versions' => [$record['name'] => self::VERSION]]], JSON_UNESCAPED_SLASHES);
        $step('candidate repository', [$composer, 'config', 'repositories.lab-'.ConnectorForwardPackages::REPO, (string) $repository]);
        $version = $candidate['version'];
        $constraint = is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? self::VERSION." as {$version}" : self::VERSION;
        $step('require', [$composer, 'require', '--no-interaction', '--no-progress', '--update-no-dev', $record['name'].':'.$constraint]);
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $info = [
            'key' => basename($dir),
            'candidates' => array_map(static fn (array $r): array => ['name' => $r['name'], 'commit' => $r['commit']], $records),
            'release' => $version,
            'overlay' => ConnectorForwardPackages::overlayHash(self::overlay()),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the connector-forward host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/host-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
