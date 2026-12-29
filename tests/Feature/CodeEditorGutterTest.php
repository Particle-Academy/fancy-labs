<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorChecks;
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
        $this->assertCount(12, $judged['steps']);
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
                foreach (['missing', 'wrong-label', 'misaligned', 'duplicate', 'unmeasured', 'wrong-target', 'wrong-size'] as $fault) {
                    $capture = $this->capture();
                    $value = &$capture['browsers'][$browser]['gutter'][$case];
                    match ($fault) {
                        'missing' => array_pop($value['stops'][3]['numbers']),
                        'wrong-label' => $value['stops'][2]['numbers'][0]['text'] = 'Wrong',
                        'misaligned' => $value['stops'][4]['numbers'][0]['top'] += 2.01 * $value['zoom'],
                        'duplicate' => $value['stops'][1]['numbers'][] = $value['stops'][1]['numbers'][0],
                        'unmeasured' => $value['extent_at_zero_height'] = null,
                        'wrong-target' => $value['stops'][4] = $value['stops'][0],
                        'wrong-size' => $value['lines'] = 10,
                    };
                    $step = $browser.($case === 'normal' ? '.gutter' : '.gutter-zoom');
                    $this->assertContains($step, array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'), $browser.' '.$case.' '.$fault);
                    unset($value);
                }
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
