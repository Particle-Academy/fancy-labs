<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class PwaUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = PwaFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/pwa-fixture.json') || ! is_file($directory.'/pwa-result.json')) {
            throw new RuntimeException('Pwa usage needs its original finite browser receipts.');
        }
        $fixture = json_decode(File::get($directory.'/pwa-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/pwa-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['pwa_fixture'] ?? null) !== $fixture
            || PwaFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || PwaFixture::bundles($fixture['dir']) !== ($fixture['bundles'] ?? null)
            || PwaChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Pwa usage has no complete execution of the exact selected bytes.');
        }

        return [['repo' => PwaPackages::REPO, 'name' => PwaPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
