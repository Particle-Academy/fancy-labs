<?php

declare(strict_types=1);

namespace App\Lab\CatalogPython;

use App\Lab\Certify\PythonCandidate;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class CatalogUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = PythonCandidate::selected(CatalogPackages::REPO, CatalogPackages::NAME)
            ?? throw new RuntimeException('Install the selected Python catalog candidate first.');
        $candidate->python();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/catalog-python-result.json')) {
            throw new RuntimeException('Catalog usage needs its original finite HTTP receipts.');
        }
        $capture = json_decode(File::get($directory.'/catalog-python-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (CatalogChecks::evaluate($capture, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Catalog usage has no complete successful consumer execution.');
        }
        [$credit] = $candidate->proven([$directory.'/catalog-python-execution.json']);

        return [$credit];
    }
}
