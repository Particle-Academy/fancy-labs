<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

use App\Lab\Certify\UsedPackages;
use Illuminate\Support\Facades\File;
use LabHashChain\Provenance;
use RuntimeException;

/** Settlement reads the saved native evidence and installed bytes again. */
final class HashChainUsage
{
    public static function collect(string $project, string $runDir, int $exit): array
    {
        $marker = $project.'/'.HashChainHost::MARKER;
        $report = $runDir.'/hash-chain-result.json';
        if (! is_file($marker) || ! is_file($report) || filesize($report) > (int) config('lab.hash_chain.max_evidence_bytes')) {
            throw new RuntimeException('The hash-chain lane has no complete bounded native receipt.');
        }
        $host = json_decode(File::get($marker), true, flags: JSON_THROW_ON_ERROR);
        $candidate = $host['candidate'] ?? [];
        require_once HashChainHost::overlay().'/Provenance.php';
        Provenance::installed($project, $candidate);
        $matrix = json_decode(File::get($report), true, flags: JSON_THROW_ON_ERROR);
        $judged = HashChainChecks::evaluate($matrix, $candidate, $exit);
        if ($judged['failures'] !== []) {
            throw new RuntimeException('The saved hash-chain database evidence does not pass its independent checks.');
        }
        $used = UsedPackages::fromProject($project, [HashChainPackages::NAME]);
        if (count($used) !== 1 || $used[0]['repo'] !== HashChainPackages::REPO || $used[0]['reference'] !== $candidate['commit']) {
            throw new RuntimeException('The hash-chain receipt and actual installed candidate commit differ.');
        }

        return $used;
    }
}
