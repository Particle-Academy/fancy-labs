<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorChecks;
use Tests\Support\CodeEditorColourFixture;
use Tests\TestCase;

final class CodeEditorColourTest extends TestCase
{
    private function capture(): array
    {
        $capture = CodeEditorBrowserTest::good();
        $capture['browsers']['chromium']['colour'] = CodeEditorColourFixture::cases();

        return $capture;
    }

    public function test_native_rows_independently_check_actual_coloured_text_and_bands(): void
    {
        $judged = CodeEditorChecks::evaluate($this->capture(), 0);
        $this->assertSame([], $judged['failures']);
        foreach (['chromium.colour', 'chromium.colour-0.9', 'chromium.colour-1.1'] as $step) {
            $this->assertContains($step, array_column($judged['steps'], 'call'));
        }
    }

    public function test_missing_coloured_observations_cannot_reuse_a_gutter_only_pass(): void
    {
        $capture = $this->capture();
        unset($capture['browsers']['chromium']['colour']);
        foreach (['chromium.colour', 'chromium.colour-0.9', 'chromium.colour-1.1'] as $step) {
            $this->assertContains($step, array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'));
        }
    }

    public function test_opaque_zero_rgb_channels_are_not_transparency(): void
    {
        $capture = $this->capture();
        $case = &$capture['browsers']['chromium']['colour']['normal'];
        $case['stops'][0]['text'][0]['colors'] = ['rgb(0, 0, 0)', 'rgb(255, 0, 0)'];
        $case['stops'][0]['bands'][0]['background'] = 'rgb(0, 0, 0)';
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_an_offscreen_initial_estimate_is_not_a_visible_band_verdict(): void
    {
        $capture = $this->capture();
        $case = &$capture['browsers']['chromium']['colour']['zoom-0.9'];
        $case['stops'][0]['bands'][4]['top'] += 69 * $case['zoom'];
        $case['stops'][0]['bands'][4]['bottom'] += 69 * $case['zoom'];
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_each_broken_coloured_layer_fails_only_its_own_zoom_case(): void
    {
        foreach (['normal' => 'chromium.colour', 'zoom-0.9' => 'chromium.colour-0.9', 'zoom-1.1' => 'chromium.colour-1.1'] as $case => $step) {
            foreach (['missing-text', 'shifted-text', 'wrong-text', 'uncoloured', 'zero-text-height', 'duplicate-text',
                'missing-band', 'shifted-band', 'band-top-only', 'band-bottom-only', 'duplicate-band', 'wrong-band', 'zero-band-height', 'transparent-band', 'transparent-background', 'unmeasured', 'missing-stop'] as $fault) {
                $capture = $this->capture();
                $value = &$capture['browsers']['chromium']['colour'][$case];
                $stop = &$value['stops'][1];
                match ($fault) {
                    'missing-text' => array_pop($stop['text']),
                    'shifted-text' => $stop['text'][0] = array_replace($stop['text'][0], ['top' => $stop['text'][0]['top'] + 3 * $value['zoom'], 'bottom' => $stop['text'][0]['bottom'] + 3 * $value['zoom']]),
                    'wrong-text' => $stop['text'][0]['text'] = 'const line00001 = "wrong";',
                    'uncoloured' => $stop['text'][0]['colors'] = ['rgb(10, 20, 30)'],
                    'zero-text-height' => $stop['text'][0]['bottom'] = $stop['text'][0]['top'],
                    'duplicate-text' => $stop['text'][] = $stop['text'][0],
                    'missing-band' => array_splice($stop['bands'], 2, 1),
                    'shifted-band' => $stop['bands'][2] = array_replace($stop['bands'][2], ['top' => $stop['bands'][2]['top'] + 3 * $value['zoom'], 'bottom' => $stop['bands'][2]['bottom'] + 3 * $value['zoom']]),
                    'band-top-only' => $stop['bands'][2]['top'] += 3 * $value['zoom'],
                    'band-bottom-only' => $stop['bands'][2]['bottom'] += 3 * $value['zoom'],
                    'duplicate-band' => $stop['bands'][] = $stop['bands'][2],
                    'wrong-band' => $stop['bands'][2]['line'] = '2',
                    'zero-band-height' => $stop['bands'][2]['bottom'] = $stop['bands'][2]['top'],
                    'transparent-band' => $stop['bands'][2]['opacity'] = 0,
                    'transparent-background' => $stop['bands'][2]['background'] = 'rgba(100, 120, 140, 0)',
                    'unmeasured' => $value['extent_at_zero_height'] = null,
                    'missing-stop' => array_pop($value['stops']),
                };
                unset($stop, $value);
                $this->assertSame([$step], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))), $case.' '.$fault);
            }
        }
    }
}
