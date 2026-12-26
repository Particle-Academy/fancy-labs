<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A failed converter is a lab failure, even when it leaves plausible JSON. */
final class CoverageConverter
{
    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    public static function run(Process $process, string $out, string $what): array
    {
        try {
            $process->run();
        } finally {
            File::put(substr($out, 0, -5).'.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        }
        if (! $process->isSuccessful()) {
            throw new RuntimeException($what.': coverage conversion failed (exit '.var_export($process->getExitCode(), true).'): '.substr($process->getErrorOutput() ?: $process->getOutput(), -1000));
        }
        $json = is_file($out) ? json_decode((string) file_get_contents($out), true) : null;

        return is_array($json) && ($json['files'] ?? 0) > 0
            ? ['packages' => array_values($json['packages']), 'scripts' => (int) $json['scripts'], 'unmapped' => array_values($json['unmapped'])]
            : ['packages' => [], 'scripts' => 0, 'unmapped' => ["{$what}: no coverage was written"]];
    }
}
