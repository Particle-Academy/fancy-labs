<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use RuntimeException;

/** The courses host's optional writer, from the existing exact-restore ledger. */
final class CoursesFinePrintCandidate
{
    public static function selected(): ?array
    {
        $entry = (new CandidateInstaller)->state()['fine-print'] ?? null;
        if ($entry === null) {
            return null;
        }
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path'
            || ($entry['ecosystem'] ?? null) !== 'packagist' || ($entry['name'] ?? null) !== 'particle-academy/fine-print'
            || ! is_string($entry['path'] ?? null) || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || preg_match('/^\d+\.\d+\.\d+$/D', (string) ($entry['version'] ?? '')) !== 1) {
            throw new RuntimeException('The fine-print candidate is not a verifiable host-path tree; release fallback refused.');
        }
        $artifact = (new FixtureCandidateHistory(dirname($entry['path'])))->snapshot($entry);
        if (($entry['artifact'] ?? null) !== $artifact) {
            throw new RuntimeException('The fine-print candidate bytes differ from its retained artifact; release fallback refused.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
    }

    /** Recheck the captured selection before the worker persists certification credit. */
    public static function verifyReceipt(array $summary, array $used): void
    {
        if (($summary['package'] ?? null) !== 'laravel-courses') {
            return;
        }
        $current = self::selected();
        $record = $summary['selected_fine_print'] ?? null;
        if ($current === null && $record === null) {
            return;
        }
        if ($current === null || ! is_array($record) || ($record['commit'] ?? null) !== $current['commit']
            || ($record['tree_sha256'] ?? null) !== $current['tree_sha256']) {
            throw new RuntimeException('The fine-print selection changed before the courses usage was persisted.');
        }
        self::verify($summary['project_dir'], $used, $current);
    }

    /** A loaded release, absent writer, or changed installed tree is a failed run, never candidate credit. */
    public static function verify(string $host, array $used, array $selected): void
    {
        $actual = array_column($used, 'reference', 'repo')['fine-print'] ?? null;
        if ($actual !== $selected['commit']) {
            throw new RuntimeException('The courses run did not load the selected fine-print commit '.$selected['commit'].'.');
        }
        if (AdvisorProvenance::files($host.'/vendor/particle-academy/fine-print') !== $selected['files']) {
            throw new RuntimeException('The courses host loaded fine-print with bytes different from the selected candidate.');
        }
        $current = self::selected();
        if ($current === null || $current['commit'] !== $selected['commit'] || $current['tree_sha256'] !== $selected['tree_sha256']) {
            throw new RuntimeException('The selected fine-print candidate changed during the courses run.');
        }
    }
}
