<?php

declare(strict_types=1);

namespace App\Lab\Devtools;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class DevtoolsUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = DevtoolsFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/devtools-fixture.json') || ! is_file($directory.'/devtools-result.json')) {
            throw new RuntimeException('Devtools usage needs its original finite browser receipts.');
        }
        $fixture = json_decode(File::get($directory.'/devtools-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/devtools-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['devtools_fixture'] ?? null) !== $fixture
            || DevtoolsFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || DevtoolsFixture::bundles($fixture['dir']) !== ($fixture['bundles'] ?? null)
            || DevtoolsChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Devtools usage has no complete execution of the exact selected bytes.');
        }

        return [['repo' => DevtoolsPackages::REPO, 'name' => DevtoolsPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
