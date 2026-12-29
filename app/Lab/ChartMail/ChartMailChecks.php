<?php

declare(strict_types=1);

namespace App\Lab\ChartMail;

use LabChartMail\Cases;
use LabChartMail\Mime;
use LabChartMail\Png;
use RuntimeException;
use Throwable;

final class ChartMailChecks
{
    public static function evaluate(string $dir, array $result, int $exit): array
    {
        foreach (['Cases', 'Png', 'Mime'] as $class) {
            require_once base_path('lanes/chart-mail/host/'.$class.'.php');
        }
        $settings = (array) config('lab.chart_mail');
        $steps = $failures = [];
        $check = static function (string $name, callable $test) use (&$steps, &$failures): void {
            try {
                $detail = $test();
                $steps[] = ['index' => count($steps), 'call' => $name, 'pass' => true, 'by' => 'checks', 'detail' => $detail];
            } catch (Throwable $error) {
                $steps[] = ['index' => count($steps), 'call' => $name, 'pass' => false, 'by' => 'checks', 'problems' => [$error->getMessage()]];
                $failures[] = ['check' => $name, 'detail' => $error->getMessage()];
            }
        };
        $check('driver', static function () use ($exit): void {
            if ($exit !== 0) {
                throw new RuntimeException('The native queued-mail driver did not exit zero.');
            }
        });
        $check('queue', static function () use ($result): void {
            if (! is_int($result['producer_pid'] ?? null) || $result['producer_pid'] <= 0 || ! is_int($result['worker_pid'] ?? null) || $result['worker_pid'] <= 0
                || $result['producer_pid'] === $result['worker_pid'] || ($result['queued'] ?? null) !== count(Cases::IDS)
                || ($result['remaining'] ?? null) !== 0 || ($result['failed_jobs'] ?? null) !== 0) {
                throw new RuntimeException('A separate real worker must drain all queued mail without failures.');
            }
        });
        $check('inventory', static function () use ($result): void {
            if (array_keys($result['cases'] ?? []) !== Cases::IDS) {
                throw new RuntimeException('The exact six-case chart mail inventory is missing or changed.');
            }
        });
        foreach (Cases::IDS as $id) {
            $case = $result['cases'][$id] ?? [];
            $drawn = in_array($id, ['chart', 'echart'], true);
            $check($id.'.result', static function () use ($case, $drawn, $id, $result): void {
                $reason = ['gauge' => 'unsupported', 'arabic' => 'text', 'pixels' => 'too_many_pixels', 'points' => 'too_many_points'][$id] ?? null;
                if (($case['drawn'] ?? null) !== $drawn || ($case['reason'] ?? null) !== $reason || ! array_key_exists('reason', $case)
                    || ($case['worker_pid'] ?? null) !== ($result['worker_pid'] ?? null)
                    || ! in_array('FancyCms\\Charts\\ChartImage::render', $case['operations'] ?? [], true)
                    || ($drawn && (! in_array('FinePrint\\Render\\Drawing::png', $case['operations'] ?? [], true) || ($case['alt'] ?? null) !== Cases::alt($id)))
                    || (! $drawn && (! is_string($case['message'] ?? null) || $case['message'] === ''))
                    || ($id === 'gauge' && ! str_contains(strtolower($case['message'] ?? ''), 'gauge'))
                    || ($id === 'arabic' && ! str_contains($case['message'] ?? '', 'U+0645'))) {
                    throw new RuntimeException('Draw/refusal, execution, alt or exact diagnostic does not match the authored case.');
                }
            });
            $check($id.'.mail', static function () use ($dir, $id, $drawn, $settings, $result): array {
                $png = $drawn ? self::read($dir.'/images/'.$id.'.png', $settings['max_artifact_bytes']) : null;

                return Mime::inspect(self::read($dir.'/mail/'.$id.'.eml', $settings['max_artifact_bytes']), $png, $drawn ? Cases::alt($id) : null,
                    $settings + ['nonce' => $result['nonce'] ?? null, 'case_id' => $id]);
            });
            if ($drawn) {
                $check($id.'.pixels', static fn (): array => Png::measure(self::read($dir.'/images/'.$id.'.png', $settings['max_artifact_bytes']), $settings, $id === 'echart'));
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    public static function read(string $file, int $max): string
    {
        if (! is_file($file) || is_link($file) || filesize($file) > $max) {
            throw new RuntimeException('Missing, linked or oversized chart-mail evidence: '.basename($file).'.');
        }

        return (string) file_get_contents($file);
    }
}
