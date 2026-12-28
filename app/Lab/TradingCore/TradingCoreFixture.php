<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

use App\Lab\Certify\RetainedNpmCandidate;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

final class TradingCoreFixture
{
    public static function selected(): array
    {
        return RetainedNpmCandidate::selected(TradingCorePackages::REPO, TradingCorePackages::NAME,
            (new SidecarCandidates)->root(TradingCorePackages::REPO))
            ?? throw new RuntimeException('Install an exact packed fancy-trading-js candidate before the trading core reference.');
    }

    public static function verify(array $fixture): void
    {
        $selected = self::selected();
        if (($fixture['candidate'] ?? null) !== $selected || ! is_string($fixture['dir'] ?? null)) {
            throw new RuntimeException('The trading selection changed; released fallback earns no credit.');
        }
        RetainedNpmCandidate::verifyInstalled($fixture['dir'], $selected);
        if (is_link($fixture['dir'].'/consumer.mjs') || ! is_file($fixture['dir'].'/consumer.mjs')
            || hash_file('sha256', $fixture['dir'].'/consumer.mjs') !== hash_file('sha256', base_path('lanes/trading-core/consumer.mjs'))
            || ($fixture['consumer_sha256'] ?? null) !== hash_file('sha256', $fixture['dir'].'/consumer.mjs')) {
            throw new RuntimeException('The trading consumer no longer imports the public package entry.');
        }
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing trading consumer evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-trading-core-consumer', 'private' => true, 'type' => 'module',
            'dependencies' => [TradingCorePackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball'])]], JSON_THROW_ON_ERROR));
        $timeout = (int) config('lab.trading_core.install_timeout');
        if ($timeout < 1) {
            throw new RuntimeException('The trading consumer install timeout must be positive.');
        }
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--offline', '--ignore-scripts', '--no-audit', '--no-fund'],
            $directory, KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']), null,
            $timeout);
        $process->run();
        File::put($directory.'/install.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The offline trading consumer install failed; see install.log.');
        }
        File::copy(base_path('lanes/trading-core/consumer.mjs'), $directory.'/consumer.mjs');
        $fixture = ['dir' => $directory, 'candidate' => $candidate, 'consumer_sha256' => hash_file('sha256', $directory.'/consumer.mjs')];
        self::verify($fixture);

        return $fixture;
    }
}
