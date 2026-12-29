<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ChartMail\ChartMailChecks;
use App\Lab\ChartMail\ChartMailHost;
use Illuminate\Support\Facades\File;
use LabChartMail\Cases;
use LabChartMail\Mime;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChartMailEvidence;
use Tests\TestCase;

final class ChartMailExtraControlsTest extends TestCase
{
    private function fixture(): array
    {
        $dir = storage_path('framework/testing/chart-mail-extra-'.bin2hex(random_bytes(6)));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return [$dir, ChartMailEvidence::write($dir)];
    }

    public static function imageFormats(): array
    {
        return [['image/png'], ['image/jpeg'], ['image/svg+xml']];
    }

    #[DataProvider('imageFormats')]
    public function test_a_refusal_mail_cannot_carry_an_image_even_without_an_html_image_tag(string $type): void
    {
        [$dir, $capture] = $this->fixture();
        $file = $dir.'/mail/gauge.eml';
        $extra = "--chart-boundary\r\nContent-Type: ".$type."\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('Synthetic image control')."\r\n";
        File::put($file, str_replace("--chart-boundary--\r\n", $extra."--chart-boundary--\r\n", File::get($file)));
        $this->assertSame(['gauge.mail'], array_column(ChartMailChecks::evaluate($dir, $capture, 0)['failures'], 'check'));
    }

    public static function limits(): array
    {
        return [
            'body size' => ['max_artifact_bytes', 100],
            'headers size' => ['max_header_bytes', 20],
            'nesting' => ['mime_depth', 0],
            'part count' => ['mime_parts', 1],
        ];
    }

    #[DataProvider('limits')]
    public function test_mime_bounds_cannot_be_ignored(string $key, int $limit): void
    {
        [$dir, $capture] = $this->fixture();
        config(['lab.chart_mail.'.$key => $limit]);
        $this->assertContains($key === 'mime_parts' ? 'chart.mail' : 'gauge.mail', array_column(ChartMailChecks::evaluate($dir, $capture, 0)['failures'], 'check'));
    }

    #[DataProvider('limits')]
    public function test_the_mime_reader_enforces_its_limits_independently_of_the_outer_file_reader(string $key, int $limit): void
    {
        [$dir] = $this->fixture();
        require_once ChartMailHost::overlay().'/Cases.php';
        require_once ChartMailHost::overlay().'/Mime.php';
        $this->expectException(\RuntimeException::class);
        Mime::inspect(File::get($dir.'/mail/chart.eml'), File::get($dir.'/images/chart.png'),
            Cases::alt('chart'), array_replace((array) config('lab.chart_mail'), [$key => $limit]));
    }

    public function test_invalid_base64_and_a_false_png_content_type_are_refused(): void
    {
        foreach (['base64', 'format'] as $fault) {
            [$dir, $capture] = $this->fixture();
            $file = $dir.'/mail/chart.eml';
            $raw = File::get($file);
            $raw = $fault === 'format' ? str_replace('Content-Type: image/png', 'Content-Type: image/jpeg', $raw)
                : str_replace(chunk_split(base64_encode(File::get($dir.'/images/chart.png')), 76, "\r\n"), 'invalid$$base64'."\r\n", $raw);
            File::put($file, $raw);
            $this->assertSame(['chart.mail'], array_column(ChartMailChecks::evaluate($dir, $capture, 0)['failures'], 'check'));
        }
    }

    public function test_a_newer_selected_or_configured_version_flags_a_floor_review_without_refusing_the_candidate(): void
    {
        config(['lab.chart_mail.cms_version' => '0.13.0', 'lab.chart_mail.fine_print_version' => '0.10.0']);
        $plain = ChartMailHost::floorReview([]);
        $this->assertFalse($plain['fancy-cms']['review_required']);
        $this->assertFalse($plain['fine-print']['review_required']);
        $new = ChartMailHost::floorReview([['repo' => 'fancy-cms', 'version' => '0.13.1']]);
        $this->assertTrue($new['fancy-cms']['review_required']);
        $this->assertSame('0.13.0', $new['fancy-cms']['minimum']);
        config(['lab.chart_mail.fine_print_version' => '0.10.1']);
        $this->assertTrue(ChartMailHost::floorReview([])['fine-print']['review_required']);
    }
}
