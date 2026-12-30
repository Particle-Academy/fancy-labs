<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CodeEditorColourFixture;
use Tests\TestCase;

final class CodeEditorColourVisibilityTest extends TestCase
{
    private function capture(): array
    {
        $capture = CodeEditorBrowserTest::good();
        $capture['browsers']['chromium']['colour'] = CodeEditorColourFixture::cases();

        return $capture;
    }

    public static function unexpectedLayers(): iterable
    {
        foreach (['normal' => 'chromium.colour', 'zoom-0.9' => 'chromium.colour-0.9', 'zoom-1.1' => 'chromium.colour-1.1'] as $case => $step) {
            foreach (['out-of-view-band', 'unlabelled-band', 'unknown-band', 'out-of-view-text', 'unlabelled-text', 'unknown-text', 'wrong-row-text'] as $fault) {
                yield $case.' '.$fault => [$case, $step, $fault];
            }
        }
    }

    #[DataProvider('unexpectedLayers')]
    public function test_unexpected_drawn_layers_fail_their_own_case(string $case, string $step, string $fault): void
    {
        $capture = $this->capture();
        $stop = &$capture['browsers']['chromium']['colour'][$case]['stops'][1];
        $band = str_contains($fault, 'band');
        $extra = $band ? $stop['bands'][2] : $stop['text'][1];
        $extra['line'] = match ($fault) {
            'unlabelled-band', 'unlabelled-text' => null,
            'unknown-band', 'unknown-text' => 'not-a-row',
            default => '1',
        };
        if ($fault === 'wrong-row-text') {
            $extra['text'] = 'const line00001 = "blue";';
        }
        $stop[$band ? 'bands' : 'text'][] = $extra;
        $this->assertSame([$step], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }

    public function test_extra_colour_zoom_case_is_refused(): void
    {
        $capture = $this->capture();
        $capture['browsers']['chromium']['colour']['zoom-1.2'] = $capture['browsers']['chromium']['colour']['normal'];
        $this->assertSame(['chromium.colour'], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }

    public static function invalidRectangles(): iterable
    {
        foreach (['normal' => 'chromium.colour', 'zoom-0.9' => 'chromium.colour-0.9', 'zoom-1.1' => 'chromium.colour-1.1'] as $case => $step) {
            foreach (['text', 'bands'] as $layer) {
                foreach ([
                    'missing both' => [],
                    'missing top' => ['bottom' => -70],
                    'missing bottom' => ['top' => -90],
                    'null top' => ['top' => null, 'bottom' => -70],
                    'nonfinite top' => ['top' => NAN, 'bottom' => -70],
                    'nonfinite bottom' => ['top' => -90, 'bottom' => NAN],
                    'inverted' => ['top' => -70, 'bottom' => -90],
                    'zero height' => ['top' => -70, 'bottom' => -70],
                ] as $fault => $rectangle) {
                    yield $case.' '.$layer.' '.$fault => [$case, $step, $layer, $rectangle];
                }
            }
        }
    }

    #[DataProvider('invalidRectangles')]
    public function test_an_extra_layer_without_a_valid_rectangle_cannot_be_skipped(string $case, string $step, string $layer, array $rectangle): void
    {
        $capture = $this->capture();
        // Otherwise offscreen: only validating the geometry can refuse it.
        $capture['browsers']['chromium']['colour'][$case]['stops'][0][$layer][] = ['line' => null, ...$rectangle];
        $this->assertSame([$step], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }

    public function test_partly_clipped_text_and_highlight_rows_are_allowed(): void
    {
        $capture = $this->capture();
        foreach ($capture['browsers']['chromium']['colour'] as &$case) {
            $stop = &$case['stops'][1];
            $stop['visible_top'] = $stop['bands'][1]['top'] + 3 * $case['zoom'];
            $stop['visible_bottom'] = $stop['bands'][3]['bottom'] - 3 * $case['zoom'];
            unset($stop);
        }
        unset($case);
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_truly_offscreen_extra_observations_are_unjudged(): void
    {
        $capture = $this->capture();
        $stop = &$capture['browsers']['chromium']['colour']['normal']['stops'][0];
        $stop['bands'][] = ['line' => null, 'top' => -90, 'bottom' => -70];
        $stop['text'][] = ['line' => null, 'top' => -90, 'bottom' => -70];
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public static function changedFacts(): iterable
    {
        yield 'lines' => ['lines', 19999];
        yield 'language' => ['language', 'text'];
        yield 'bytes' => ['text_bytes', 1];
        yield 'hash' => ['text_sha256', str_repeat('0', 64)];
        yield 'wrap' => ['wrap', 'pre-wrap'];
        yield 'zoom' => ['zoom', 1.01];
        yield 'panel height' => ['panel_height', 670.5];
    }

    #[DataProvider('changedFacts')]
    public function test_each_authored_capture_fact_is_checked(string $key, mixed $wrong): void
    {
        $capture = $this->capture();
        $capture['browsers']['chromium']['colour']['normal'][$key] = $wrong;
        $this->assertSame(['chromium.colour'], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }

    public function test_a_valid_scroll_inventory_must_actually_reach_each_target(): void
    {
        $capture = $this->capture();
        $case = &$capture['browsers']['chromium']['colour']['normal'];
        $case['stops'][2] = array_replace($case['stops'][0], ['target' => 20000]);
        $this->assertSame(['chromium.colour'], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }

    public static function layerKinds(): iterable
    {
        yield 'text row limit' => ['text'];
        yield 'band limit' => ['bands'];
    }

    #[DataProvider('layerKinds')]
    public function test_each_layer_inventory_is_bounded_even_offscreen(string $kind): void
    {
        $capture = $this->capture();
        config()->set('lab.code_editor.max_gutter_rows', 256);
        $items = &$capture['browsers']['chromium']['colour']['normal']['stops'][0][$kind];
        while (count($items) <= 256) {
            $items[] = ['line' => null, 'top' => -90, 'bottom' => -70];
        }
        $this->assertSame(['chromium.colour'], array_values(array_unique(array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'))));
    }
}
