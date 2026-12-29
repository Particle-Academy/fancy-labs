<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ChartMail\ChartMailChecks;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $expected = ['exit' => 'driver', 'worker' => 'queue', 'queue' => 'queue', 'inventory' => 'inventory', 'reason' => 'gauge.result',
            'loaded-only' => 'chart.result', 'alt' => 'chart.mail', 'inline' => 'chart.mail', 'table' => 'chart.mail', 'png-bytes' => 'chart.mail', 'mime-run' => 'chart.mail'];
        foreach ($expected as $fault => $check) {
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
            if ($fault === 'png-bytes') {
                $file = $dir.'/images/chart.png';
                $image = imagecreatefrompng($file);
                imagesetpixel($image, 0, 0, 0x010203);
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
            $this->assertContains($check, array_column(ChartMailChecks::evaluate($dir, $result, $exit)['failures'], 'check'), $fault.' did not fail its own check');
        }
    }

    public static function pixelFaults(): array
    {
        $geometry = 'Decoded bar heights or missing category position differ from the authored values.';
        $gap = 'Missing line value was drawn as zero or connected across its gap.';
        $line = 'Line values do not share the bar scale, or the real line is absent.';

        return [
            'dimensions' => ['dimensions', 'chart', 'PNG dimensions/type differ from width times density or exceed the decoding bound.'],
            'decode' => ['decode', 'chart', 'GD could not decode the chart PNG.'],
            'bar-count' => ['bar-count', 'chart', 'Expected three nonzero bars and one retained missing slot.'],
            'bar-height' => ['bar-height', 'chart', $geometry],
            'slot-position' => ['slot-position', 'chart', $geometry],
            'baseline' => ['baseline', 'chart', $geometry],
            'line-missing' => ['line-missing', 'echart', $line],
            'line-wrong' => ['line-wrong', 'echart', $line],
            'line-gap' => ['line-gap', 'echart', $gap],
            'line-zero' => ['line-zero', 'echart', $gap],
        ];
    }

    #[DataProvider('pixelFaults')]
    public function test_a_damaged_png_in_both_places_fails_only_its_pixel_check(string $fault, string $id, string $message): void
    {
        [$dir, $result] = $this->fixture();
        ChartMailEvidence::replacePng($dir, $id, ChartMailEvidence::png($fault));
        $checks = ChartMailChecks::evaluate($dir, $result, 0);
        $this->assertSame([['check' => $id.'.pixels', 'detail' => $message]], $checks['failures']);
        $mail = array_values(array_filter($checks['steps'], static fn (array $step): bool => $step['call'] === $id.'.mail'));
        $this->assertTrue($mail[0]['pass'], 'The MIME bytes must agree, leaving only the intended geometric refusal.');
    }
}
