<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use LabHashChain\Provenance;
use RuntimeException;

/** Only this explicit retained candidate may enter the consumer. */
final class HashChainCandidates
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[HashChainPackages::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path'
            || ($entry['ecosystem'] ?? null) !== 'packagist' || ($entry['name'] ?? null) !== HashChainPackages::NAME
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1 || ! is_string($entry['path'] ?? null)) {
            throw new RuntimeException('Install a retained fancy-hash-chain candidate before this zero-paid reference.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory(dirname($entry['path'])))->snapshot($entry)) {
            throw new RuntimeException('The selected hash-chain artifact differs from its retained provenance.');
        }
        require_once HashChainHost::overlay().'/Provenance.php';
        $files = Provenance::files($entry['path']);
        $manifest = json_decode(file_get_contents($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== HashChainPackages::NAME) {
            throw new RuntimeException('The selected hash-chain manifest names another package.');
        }
        $repos = rtrim((string) config('lab.hash_chain.package_repos'), '/\\');
        AdvisorCandidates::assertSource($entry['path'], $repos.'/'.HashChainPackages::REPO, $entry['commit'], $files);

        // A first candidate need not have a release heading yet. Do not invent a
        // release version: Composer and the receipt say dev-lab-candidate.
        $version = is_string($entry['version'] ?? null) && preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/D', $entry['version']) === 1
            ? $entry['version'] : 'dev-lab-candidate';

        return ['name' => HashChainPackages::NAME, 'kind' => 'composer', 'commit' => $entry['commit'],
            'path' => str_replace('\\', '/', (string) realpath($entry['path'])), 'version' => $version,
            'files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))];
    }
}
