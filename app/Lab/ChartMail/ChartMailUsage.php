<?php

declare(strict_types=1);

namespace App\Lab\ChartMail;

use App\Lab\Certify\UsedPackages;
use RuntimeException;

final class ChartMailUsage
{
    public static function collect(array $summary): array
    {
        $host = $summary['project_dir'] ?? '';
        $dir = $summary['run_dir'] ?? '';
        if (! is_string($host) || ! is_string($dir) || $host === '' || $dir === '') {
            throw new RuntimeException('The chart-mail lane has no complete native receipt.');
        }
        $packages = ChartMailHost::verify($host);
        $max = (int) config('lab.chart_mail.max_artifact_bytes');
        $result = json_decode(ChartMailChecks::read($dir.'/chart-mail-result.json', $max), true, flags: JSON_THROW_ON_ERROR);
        $exit = json_decode(ChartMailChecks::read($dir.'/chart-mail-exit.json', $max), true, flags: JSON_THROW_ON_ERROR);
        $job = json_decode(ChartMailChecks::read($dir.'/chart-mail-job.json', $max), true, flags: JSON_THROW_ON_ERROR);
        if (ChartMailChecks::evaluate($dir, $result, $exit['exit'] ?? -1)['failures'] !== []
            || ($summary['driver_exit'] ?? null) !== $exit['exit']
            || ($result['nonce'] ?? null) !== ($job['nonce'] ?? null) || ! is_string($result['nonce'] ?? null)
            || $result['producer_pid'] !== ($exit['processes']['produce']['pid'] ?? null)
            || $result['worker_pid'] !== ($exit['processes']['work']['pid'] ?? null)
            || ($exit['processes']['produce']['exit'] ?? null) !== 0 || ($exit['processes']['work']['exit'] ?? null) !== 0) {
            throw new RuntimeException('Chart-mail native process, queue or independent evidence is incomplete.');
        }
        foreach ($result['cases'] as $case) {
            if (($case['nonce'] ?? null) !== $result['nonce']) {
                throw new RuntimeException('Chart-mail case belongs to a different queued run.');
            }
        }
        foreach (['chart', 'echart'] as $id) {
            foreach ($packages as $repo => $package) {
                $file = $repo === 'fancy-cms' ? 'src/Charts/ChartImage.php' : 'src/Render/Drawing.php';
                if (($result['cases'][$id]['loaded'][$repo] ?? null) !== ['commit' => $package['commit'], 'file' => $file, 'sha256' => $package['files'][$file] ?? null]) {
                    throw new RuntimeException('Chart-mail operation code did not execute from its exact verified install.');
                }
            }
        }
        $used = UsedPackages::fromProject($host, array_values(ChartMailHost::PACKAGES));
        if (count($used) !== 2) {
            throw new RuntimeException('Chart-mail must record both actual package commits.');
        }
        foreach ($used as $entry) {
            if (($packages[$entry['repo']]['commit'] ?? null) !== $entry['reference']) {
                throw new RuntimeException('Chart-mail coverage cannot credit a release as the selected commit.');
            }
        }

        return $used;
    }
}
