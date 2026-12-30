<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CodeEditorGutterFixture;
use Tests\TestCase;

final class CodeEditorGutterTest extends TestCase
{
    private function capture(): array
    {
        $capture = CodeEditorBrowserTest::good();
        foreach (['chromium', 'webkit'] as $browser) {
            $capture['browsers'][$browser]['gutter'] = CodeEditorGutterFixture::cases($browser);
        }

        return $capture;
    }

    public function test_native_textarea_extent_overrules_the_different_computed_line_height(): void
    {
        $capture = $this->capture();
        $judged = CodeEditorChecks::evaluate($capture, 0);
        $this->assertSame([], $judged['failures']);
        $this->assertCount(15, $judged['steps']);
    }

    public function test_an_old_capture_without_any_gutter_measurement_cannot_pass(): void
    {
        $capture = $this->capture();
        foreach (['chromium', 'webkit'] as $browser) {
            unset($capture['browsers'][$browser]['gutter']);
        }
        $failures = array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check');
        foreach (['chromium.gutter', 'webkit.gutter', 'chromium.gutter-zoom', 'webkit.gutter-zoom'] as $step) {
            $this->assertContains($step, $failures);
        }
    }

    public function test_each_missing_wrong_or_shifted_row_is_refused_in_its_own_browser_case(): void
    {
        foreach (['chromium', 'webkit'] as $browser) {
            foreach (['normal', 'zoom-0.9', 'zoom-1.1'] as $case) {
                foreach (['missing', 'wrong-label', 'misaligned', 'duplicate', 'unmeasured', 'missing-stop', 'wrong-stop-geometry', 'wrong-size'] as $fault) {
                    $capture = $this->capture();
                    $value = &$capture['browsers'][$browser]['gutter'][$case];
                    match ($fault) {
                        'missing' => array_pop($value['stops'][3]['numbers']),
                        'wrong-label' => $value['stops'][2]['numbers'][0]['text'] = 'Wrong',
                        'misaligned' => $value['stops'][4]['numbers'][0]['top'] += 2.01 * $value['zoom'],
                        'duplicate' => $value['stops'][1]['numbers'][] = $value['stops'][1]['numbers'][0],
                        'unmeasured' => $value['extent_at_zero_height'] = null,
                        'missing-stop' => array_pop($value['stops']),
                        'wrong-stop-geometry' => $value['stops'][4] = array_replace($value['stops'][0], ['target' => $value['lines']]),
                        'wrong-size' => $value['lines'] = 10,
                    };
                    $step = $browser.($case === 'normal' ? '.gutter' : '.gutter-zoom');
                    $this->assertContains($step, array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'), $browser.' '.$case.' '.$fault);
                    unset($value);
                }
            }
        }
    }

    public static function receiptFaults(): array
    {
        return array_combine($faults = ['text-bytes', 'text-sha256', 'wrapping', 'zoom', 'panel-height', 'too-many-numbers', 'extra-zoom'], array_map(static fn (string $fault): array => [$fault], $faults));
    }

    #[DataProvider('receiptFaults')]
    public function test_each_receipt_guard_refuses_only_its_own_browser_case(string $fault): void
    {
        foreach (['chromium', 'webkit'] as $browser) {
            foreach (['normal', 'zoom-0.9', 'zoom-1.1'] as $id) {
                $capture = $this->capture();
                $case = &$capture['browsers'][$browser]['gutter'][$id];
                match ($fault) {
                    'text-bytes' => $case['text_bytes']++,
                    'text-sha256' => $case['text_sha256'] = str_repeat('0', 64),
                    'wrapping' => $case['wrap'] = 'pre-wrap',
                    'zoom' => $case['zoom'] += 0.1,
                    'panel-height' => $case['panel_height'] += 1,
                    'too-many-numbers' => $case['stops'][0]['numbers'] = array_pad($case['stops'][0]['numbers'], (int) config('lab.code_editor.max_gutter_rows') + 1, ['line' => '0', 'text' => '0', 'top' => 0]),
                    'extra-zoom' => $capture['browsers'][$browser]['gutter']['zoom-1.2'] = $case,
                };
                unset($case);
                $step = $browser.($fault === 'extra-zoom' || $id !== 'normal' ? '.gutter-zoom' : '.gutter');
                $failures = array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check')));
                $this->assertSame([$step], $failures, $browser.' '.$id.' '.$fault);
            }
        }
    }

    public function test_two_css_pixels_is_inclusive_even_at_the_far_end_under_zoom(): void
    {
        $capture = $this->capture();
        foreach (['chromium', 'webkit'] as $browser) {
            foreach (['normal', 'zoom-0.9', 'zoom-1.1'] as $id) {
                $case = &$capture['browsers'][$browser]['gutter'][$id];
                $case['stops'][4]['numbers'][0]['top'] += 2 * $case['zoom'];
                unset($case);
            }
        }
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_a_missing_zoom_case_or_unreported_native_webkit_limit_is_not_a_pass(): void
    {
        $capture = $this->capture();
        unset($capture['browsers']['webkit']['gutter']['zoom-1.1']);
        $this->assertContains('webkit.gutter-zoom', array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'));
        $capture = $this->capture();
        unset($capture['not_tested']['webkit_zoomed_200000_lines']);
        $this->assertContains('inventory', array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'));
    }
}
