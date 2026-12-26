<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use RuntimeException;

/** Candidate identity, retained artifact and installed bytes must agree; no released fallback. */
final class AuditLogCandidate
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()['fancy-audit-log'] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path' || ($entry['ecosystem'] ?? null) !== 'packagist'
            || ($entry['name'] ?? null) !== 'particle-academy/fancy-audit-log' || ! is_string($entry['path'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('The audit-log host requires an installed, verifiable fancy-audit-log candidate.');
        }
        $artifact = (new FixtureCandidateHistory(dirname($entry['path'])))->snapshot($entry);
        if (($entry['artifact'] ?? null) !== $artifact) {
            throw new RuntimeException('The audit-log candidate bytes differ from its retained artifact.');
        }
        $manifest = json_decode((string) file_get_contents($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== $entry['name']) {
            throw new RuntimeException('The audit-log candidate manifest has a different identity.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
    }

    public static function verifyReceipt(array $summary, array $used): void
    {
        if (($summary['package'] ?? null) !== 'fancy-audit-log') {
            return;
        }
        $selected = self::selected();
        $record = $summary['selected_candidate'] ?? null;
        if (! is_array($record) || ($record['repo'] ?? null) !== 'fancy-audit-log'
            || ($record['commit'] ?? null) !== $selected['commit'] || ($record['tree_sha256'] ?? null) !== $selected['tree_sha256']) {
            throw new RuntimeException('The audit-log selection changed before usage was persisted.');
        }
        self::verify($summary['project_dir'], $used, $selected);
    }

    public static function verify(string $host, array $used, array $selected): void
    {
        if ((array_column($used, 'reference', 'repo')['fancy-audit-log'] ?? null) !== $selected['commit']) {
            throw new RuntimeException('The audit-log run did not load its selected candidate commit.');
        }
        if (AdvisorProvenance::files($host.'/vendor/particle-academy/fancy-audit-log') !== $selected['files']) {
            throw new RuntimeException('The installed audit-log code differs from the selected candidate bytes.');
        }
        $current = self::selected();
        if ($current['commit'] !== $selected['commit'] || $current['tree_sha256'] !== $selected['tree_sha256']) {
            throw new RuntimeException('The audit-log candidate changed during capture.');
        }
    }
}
