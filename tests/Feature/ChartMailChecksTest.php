<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ChartMail\ChartMailChecks;
use Illuminate\Support\Facades\File;
use Tests\Support\ChartMailEvidence;
use Tests\TestCase;

final class ChartMailChecksTest extends TestCase
{
    private function fixture(): array
    {
        $dir = storage_path('framework/testing/chart-mail-'.bin2hex(random_bytes(8)));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return [$dir, ChartMailEvidence::write($dir)];
    }

    public function test_independent_png_and_actual_mime_evidence_passes(): void
    {
        [$dir, $result] = $this->fixture();
        $checks = ChartMailChecks::evaluate($dir, $result, 0);
        $this->assertSame([], $checks['failures']);
        $this->assertCount(17, $checks['steps']);
    }

    public function test_each_missing_or_wrong_contract_fails_without_trusting_the_child_verdict(): void
    {
        foreach (['exit', 'worker', 'queue', 'inventory', 'reason', 'loaded-only', 'bar-height', 'line-gap', 'dimensions', 'alt', 'inline', 'table', 'png-bytes', 'mime-run'] as $fault) {
            [$dir, $result] = $this->fixture();
            $exit = 0;
            match ($fault) {
                'exit' => $exit = 9,
                'worker' => $result['worker_pid'] = $result['producer_pid'],
                'queue' => $result['remaining'] = 1,
                'inventory' => $result['cases'] = array_diff_key($result['cases'], ['points' => true]),
                'reason' => $result['cases']['gauge']['reason'] = 'empty',
                'loaded-only' => $result['cases']['chart']['operations'] = [],
                default => null,
            };
            if (in_array($fault, ['bar-height', 'line-gap', 'dimensions', 'png-bytes'], true)) {
                $file = $dir.'/images/chart.png';
                $image = imagecreatefrompng($file);
                if ($fault === 'bar-height') {
                    imagefilledrectangle($image, 156, 400, 204, 419, 0xD12B8A);
                } elseif ($fault === 'line-gap') {
                    imageline($image, 180, 390, 500, 340, 0x168F45);
                } elseif ($fault === 'dimensions') {
                    imagedestroy($image);
                    $image = imagecreatetruecolor(30, 30);
                } else {
                    imagesetpixel($image, 0, 0, 0x010203);
                }
                imagepng($image, $file);
                imagedestroy($image);
            }
            if (in_array($fault, ['alt', 'inline', 'table', 'mime-run'], true)) {
                $file = $dir.'/mail/chart.eml';
                $text = File::get($file);
                $text = match ($fault) {
                    'alt' => str_replace('Orchard harvest.', 'Wrong harvest.', $text),
                    'inline' => str_replace('Content-Disposition: inline', 'Content-Disposition: attachment', $text),
                    'table' => str_replace('>20<', '>0<', $text),
                    'mime-run' => str_replace(str_repeat('c', 48), str_repeat('d', 48), $text),
                };
                File::put($file, $text);
            }
            $this->assertNotEmpty(ChartMailChecks::evaluate($dir, $result, $exit)['failures'], $fault.' was not detected');
        }
    }
}
