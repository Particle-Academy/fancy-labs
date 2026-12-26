<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;

final class CollectorUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = CollectorFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/collector-fixture.json') || ! is_file($directory.'/collector-result.json')) {
            throw new RuntimeException('Collector usage needs the original finite capture receipts.');
        }
        $fixture = json_decode(File::get($directory.'/collector-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/collector-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['collector_fixture']['candidate'] ?? null) !== $candidate) {
            throw new RuntimeException('The collector receipt is not bound to the selected candidate.');
        }
        $archive = new PharData($candidate['tarball']);
        foreach ($fixture['modules'] as $file => $module) {
            $path = $fixture['dir'].'/node_modules/'.CollectorPackages::NAME.'/'.$file;
            if (! is_file($path) || ($module['sha256'] ?? null) !== hash_file('sha256', $path)
                || ! isset($archive['package/'.$file]) || hash('sha256', $archive['package/'.$file]->getContent()) !== $module['sha256']) {
                throw new RuntimeException('The measured collector bundle bytes changed.');
            }
        }
        $fixture['script_has_import'] = preg_match('/\bimport\s*(?:\(|[\{\*\x22\x27])/', File::get($fixture['dir'].'/node_modules/'.CollectorPackages::NAME.'/'.CollectorFixture::BUNDLES['script'])) === 1;
        if (CollectorChecks::evaluate($result, $fixture, $summary['driver_exit'] ?? -1)['failures'] !== []) {
            throw new RuntimeException('The collector receipt has no complete successful measured execution.');
        }

        return [['repo' => CollectorPackages::REPO, 'name' => CollectorPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
