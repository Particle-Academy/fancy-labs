<?php

declare(strict_types=1);

namespace App\Lab\PdfReaderPython;

use App\Lab\Certify\PythonCandidate;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class PdfUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = PythonCandidate::selected(PdfPackages::REPO, PdfPackages::NAME)
            ?? throw new RuntimeException('Install the selected Python PDF candidate first.');
        $candidate->python();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/pdf-reader-result.json')) {
            throw new RuntimeException('PDF coverage requires its original upload receipts.');
        }
        $capture = json_decode(File::get($directory.'/pdf-reader-result.json'), true, flags: JSON_THROW_ON_ERROR);
        $oracle = self::oracle($directory);
        if (PdfChecks::evaluate($capture, $oracle, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('PDF coverage has no complete successful consumer execution.');
        }
        [$credit] = $candidate->proven([$directory.'/pdf-reader-execution.json']);

        return [$credit];
    }

    public static function oracle(string $directory): array
    {
        $oracle = json_decode(File::get($directory.'/pdf-reader-oracle.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['plain', 'hidden', 'encrypted', 'damaged'] as $case) {
            $path = $directory.'/inputs/'.$case.'.pdf';
            if (! is_file($path) || ! hash_equals((string) ($oracle['cases'][$case]['sha256'] ?? ''), hash_file('sha256', $path))) {
                throw new RuntimeException('Original generated PDF changed: '.$case);
            }
        }

        return $oracle;
    }
}
