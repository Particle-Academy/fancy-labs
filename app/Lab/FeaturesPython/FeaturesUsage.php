<?php

declare(strict_types=1);

namespace App\Lab\FeaturesPython;

use App\Lab\Certify\PythonCandidate;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class FeaturesUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = PythonCandidate::selected(FeaturesPackages::REPO, FeaturesPackages::NAME)
            ?? throw new RuntimeException('Install the selected Python features candidate first.');
        $candidate->python();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/features-python-result.json')) {
            throw new RuntimeException('Features usage needs its original finite HTTP receipts.');
        }
        $capture = json_decode(File::get($directory.'/features-python-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (FeaturesChecks::evaluate($capture, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Features usage has no complete successful consumer execution.');
        }
        [$credit] = $candidate->proven([$directory.'/features-python-execution.json']);

        return [$credit];
    }
}
