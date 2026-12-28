<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Template\ExpressionCandidate;
use RuntimeException;

/** Optional transitive consumers: selecting one never falls back to a release. */
final class CoursesCandidates
{
    public static function selected(): array
    {
        $selected = [];
        if (($writer = CoursesFinePrintCandidate::selected()) !== null) {
            $selected['fine-print'] = $writer;
        }
        if (($expression = ExpressionCandidate::selected()) !== null) {
            $selected[ExpressionCandidate::REPO] = $expression;
        }
        $template = (new CandidateInstaller)->state()['fancy-template'] ?? null;
        if ($template !== null) {
            if (! is_array($template) || ($template['kind'] ?? null) !== 'host-path' || ($template['ecosystem'] ?? null) !== 'packagist'
                || ($template['name'] ?? null) !== 'particle-academy/fancy-template' || ! is_string($template['path'] ?? null)
                || preg_match('/^[0-9a-f]{40}$/D', (string) ($template['commit'] ?? '')) !== 1
                || preg_match('/^\d+\.\d+\.\d+$/D', (string) ($template['version'] ?? '')) !== 1) {
                throw new RuntimeException('The fancy-template candidate is not a verifiable retained tree; release fallback refused.');
            }
            if (($template['artifact'] ?? null) !== (new FixtureCandidateHistory(rtrim((string) config('lab.template.root'), '/\\').'/candidates'))->snapshot($template)) {
                throw new RuntimeException('The fancy-template candidate bytes differ from the retained artifact; release fallback refused.');
            }
            $files = AdvisorProvenance::files($template['path']);
            $selected['fancy-template'] = array_replace($template, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
        }
        ksort($selected);

        return $selected;
    }

    public static function fingerprint(array $selected): array
    {
        return array_map(static fn (array $entry): array => ['commit' => $entry['commit'], 'tree_sha256' => $entry['tree_sha256']], $selected);
    }

    public static function verify(string $host, array $used, array $selected): void
    {
        $php = array_column(array_filter($used, static fn (array $entry): bool => ($entry['ecosystem'] ?? 'packagist') === 'packagist'), 'reference', 'repo');
        foreach ($selected as $repo => $entry) {
            if ($repo === 'fine-print') {
                CoursesFinePrintCandidate::verify($host, $used, $entry);
            }
            if (($php[$repo] ?? null) !== $entry['commit']) {
                throw new RuntimeException('The courses run did not load the selected '.$repo.' commit '.$entry['commit'].'.');
            }
            if (AdvisorProvenance::files($host.'/vendor/'.$entry['name']) !== $entry['files']) {
                throw new RuntimeException('The courses host loaded '.$repo.' bytes different from the selected candidate.');
            }
        }
        if (self::fingerprint($selected) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The courses candidate selection changed during the run.');
        }
    }

    public static function verifyReceipt(array $summary, array $used): void
    {
        $selected = self::selected();
        if (($summary['selected_courses_candidates'] ?? []) !== self::fingerprint($selected)) {
            throw new RuntimeException('The courses candidate selection changed before usage was persisted.');
        }
        self::verify($summary['project_dir'], $used, $selected);
    }
}
