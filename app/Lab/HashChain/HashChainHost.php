<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use LabHashChain\Provenance;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** An independent Composer consumer. No canonical application/vendor is changed. */
class HashChainHost
{
    public const NAME = 'particle-academy/fancy-hash-chain';

    public const MARKER = '.hash-chain-host.json';

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.hash_chain.root'), '/\\');
    }

    public static function overlay(): string
    {
        return base_path('lanes/hash-chain/host');
    }

    public static function manifest(array $record, array $package): array
    {
        if (($record['name'] ?? null) !== self::NAME || ($package['name'] ?? null) !== self::NAME) {
            throw new RuntimeException('The hash-chain host requires its own selected package.');
        }
        unset($package['source']);
        $package['version'] = $record['version'];
        $package['dist'] = ['type' => 'path', 'url' => $record['path'], 'reference' => $record['commit']];
        $package['transport-options'] = ['symlink' => false];

        return ['name' => 'flabs/hash-chain-host', 'type' => 'project',
            'require' => ['php' => '^8.4', self::NAME => $record['version']],
            'minimum-stability' => str_starts_with($record['version'], 'dev-') ? 'dev' : 'stable',
            'repositories' => [['type' => 'package', 'package' => $package]],
            'autoload' => ['psr-4' => ['LabHashChain\\' => 'app/']],
            'config' => ['allow-plugins' => false], 'prefer-stable' => true];
    }

    public static function inputKey(array $record, array $package, string $overlay): string
    {
        return hash('sha256', json_encode([$record, $overlay, self::manifest($record, $package)], JSON_THROW_ON_ERROR));
    }

    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $message) => null;
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/host.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the isolated hash-chain host.');
        }
        try {
            $record = $this->candidateRecord();
            $overlay = ConnectorForwardPackages::overlayHash(self::overlay());
            $package = json_decode(File::get($record['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            $input = self::inputKey($record, $package, $overlay);
            $index = $this->root().'/hosts/input-'.$input.'.json';
            if (is_file($index)) {
                $marker = json_decode(File::get($index), true, flags: JSON_THROW_ON_ERROR);
                $dir = $this->root().'/hosts/'.$marker['key'];
                $this->verify($dir, $record, $overlay, $marker);

                return $marker + ['dir' => $dir, 'built_now' => false];
            }
            $tmp = $this->root().'/hosts/build-'.$input.'.building';
            if (file_exists($tmp)) {
                throw new RuntimeException('An unfinished hash-chain host build is preserved at '.$tmp.'.');
            }
            try {
                File::ensureDirectoryExists($tmp);
                File::copyDirectory(self::overlay(), $tmp.'/app');
                File::put($tmp.'/composer.json', json_encode(self::manifest($record, $package), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
                $say('Resolve the isolated hash-chain consumer; scripts and plugins disabled.');
                $this->resolveDependencies($tmp);
                File::put($tmp.'/lab-candidates.json', json_encode([HashChainPackages::REPO => $record], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
                require_once self::overlay().'/Provenance.php';
                $proof = Provenance::installed($tmp, $record);
                $key = Provenance::key($record, File::get($tmp.'/composer.lock'), $overlay);
                $marker = ['key' => $key, 'candidate' => $record, 'candidates' => [HashChainPackages::REPO => $record], 'overlay' => $overlay,
                    'dependencies' => $proof['dependencies'], 'built_at' => now()->toIso8601String(),
                    'manifest_sha256' => hash_file('sha256', $tmp.'/composer.json')];
                File::put($tmp.'/'.self::MARKER, json_encode($marker, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $dir = $this->root().'/hosts/'.$key;
                if (file_exists($dir) || ! rename($tmp, $dir)) {
                    throw new RuntimeException('Cannot publish the isolated hash-chain host; build preserved at '.$tmp.'.');
                }
                $this->verify($dir, $record, $overlay, $marker);
                File::put($index, json_encode($marker, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), true);

                return $marker + ['dir' => $dir, 'built_now' => true];
            } catch (Throwable $error) {
                if (! is_dir($tmp)) {
                    throw $error;
                }
                $hosts = realpath($this->root().'/hosts');
                $source = realpath($tmp);
                if ($hosts === false || $source === false || is_link($tmp) || dirname($source) !== $hosts) {
                    throw new RuntimeException('Cannot preserve the failed hash-chain build outside its hosts directory.', 0, $error);
                }
                $failed = $source.'.failed-'.now('UTC')->format('Ymd-His-u').'-'.bin2hex(random_bytes(6));
                if (file_exists($failed) || ! rename($source, $failed)) {
                    throw new RuntimeException('Cannot preserve the failed hash-chain build; inspect '.$tmp.'.', 0, $error);
                }
                $log = $failed.'/build.log';
                if (! is_file($log) || File::size($log) === 0) {
                    File::put($log, $error->getMessage());
                }
                if ($error instanceof KitHostBuildFailed) {
                    throw new KitHostBuildFailed($error->step, $log, substr($error->getMessage(), -1500));
                }
                throw new RuntimeException('The isolated hash-chain host failed. Log: '.$log, 0, $error);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function candidateRecord(): array
    {
        // Stale, unrelated candidates cannot influence this consumer.
        $selected = [HashChainPackages::REPO => HashChainCandidates::selected()];

        return AdvisorCandidates::snapshot($selected, $this->root().'/snapshots')[HashChainPackages::REPO];
    }

    protected function resolveDependencies(string $tmp): void
    {
        $process = new Process([(string) config('lab.kit_site.composer'), 'update', '--no-interaction', '--no-progress',
            '--prefer-dist', '--no-dev', '--no-scripts', '--no-plugins'], $tmp, KitProcessEnv::make($tmp.'/unused.sqlite'),
            null, (float) config('lab.kit_site.build_timeout'));
        try {
            $process->run();
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
            File::put($tmp.'/build.log', $process->getOutput().$process->getErrorOutput());
        }
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('hash-chain isolated dependencies', $tmp.'/build.log', substr($process->getErrorOutput(), -1500));
        }
    }

    private function verify(string $dir, array $record, string $overlay, array $marker): void
    {
        require_once self::overlay().'/Provenance.php';
        if (preg_match('/^[0-9a-f]{64}$/D', (string) ($marker['key'] ?? '')) !== 1
            || ($marker['candidate'] ?? null) !== $record || ($marker['overlay'] ?? null) !== $overlay
            || ! is_file($dir.'/composer.json') || ! is_file($dir.'/composer.lock') || ! is_file($dir.'/lab-candidates.json')
            || hash_file('sha256', $dir.'/composer.json') !== ($marker['manifest_sha256'] ?? null)
            || json_decode(File::get($dir.'/lab-candidates.json'), true, flags: JSON_THROW_ON_ERROR) !== [HashChainPackages::REPO => $record]
            || ConnectorForwardPackages::overlayHash($dir.'/app') !== $overlay
            || Provenance::key($record, File::get($dir.'/composer.lock'), $overlay) !== $marker['key']) {
            throw new RuntimeException('Hash-chain host cache identity or driver bytes changed.');
        }
        Provenance::installed($dir, $record);
    }
}
