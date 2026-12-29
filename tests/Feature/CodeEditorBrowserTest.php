<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorChecks;
use App\Lab\CodeEditor\CodeEditorRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CodeEditorColourFixture;
use Tests\Support\CodeEditorGutterFixture;
use Tests\TestCase;

final class CodeEditorBrowserTest extends TestCase
{
    public function test_all_authored_observations_are_required(): void
    {
        $judged = CodeEditorChecks::evaluate(self::good(), 0);
        $this->assertSame([], $judged['failures']);
        $this->assertSame(CodeEditorChecks::STEPS, array_column($judged['steps'], 'call'));
        $this->assertNotContains(false, array_column($judged['steps'], 'pass'));
    }

    public static function defects(): array
    {
        return [
            'wrong undo text' => [['browsers', 'chromium', 'edits', 'enter', 'undo', 'text'], 'wrong', 'chromium.undo'],
            'wrong undo caret' => [['browsers', 'webkit', 'edits', 'tab', 'undo', 'selection'], [0, 0], 'webkit.undo'],
            'wrong redo text' => [['browsers', 'webkit', 'edits', 'enter', 'redo', 'text'], 'wrong', 'webkit.undo'],
            'wrong redo selection' => [['browsers', 'chromium', 'edits', 'tab-selection', 'redo', 'selection'], [0, 0], 'chromium.undo'],
            'wrong edit' => [['browsers', 'chromium', 'edits', 'shift-tab', 'after', 'text'], 'wrong', 'chromium.undo'],
            'caret checked without an edit' => [['browsers', 'webkit', 'caret', 'wrap-tab', 'edit', 'sha256'], str_repeat('0', 64), 'webkit.caret'],
            'wrap fixture stayed off' => [['browsers', 'chromium', 'caret', 'wrap-enter', 'wrap'], 'pre', 'chromium.caret'],
            'long file was only one viewport' => [['browsers', 'webkit', 'caret', 'nowrap-tab', 'scroll_height'], 400, 'webkit.caret'],
            'missing selected case' => [['browsers', 'webkit', 'edits', 'enter-selection'], null, 'webkit.undo'],
            'caret below viewport' => [['browsers', 'chromium', 'caret', 'nowrap-enter', 'marker'], ['top' => 430, 'bottom' => 450, 'left' => 120], 'chromium.caret'],
            'caret above viewport' => [['browsers', 'webkit', 'caret', 'wrap-enter', 'marker'], ['top' => -30, 'bottom' => -10, 'left' => 120], 'webkit.caret'],
            'caret under gutter' => [['browsers', 'chromium', 'caret', 'nowrap-tab', 'marker'], ['top' => 300, 'bottom' => 320, 'left' => 20], 'chromium.caret'],
            'hidden caret wrap on' => [['browsers', 'webkit', 'caret', 'wrap-tab', 'marker', 'left'], 1000, 'webkit.caret'],
            'large text changed' => [['browsers', 'chromium', 'large', 'undo', 'sha256'], str_repeat('0', 64), 'chromium.large'],
            'large caret changed' => [['browsers', 'webkit', 'large', 'undo', 'selection'], [0, 0], 'webkit.large'],
            'missing time' => [['browsers', 'webkit', 'large', 'timings_ms', 'undo'], null, 'webkit.large'],
            'missing browser' => [['browsers', 'webkit'], null, 'inventory'],
            'invented Firefox pass' => [['not_tested', 'firefox'], 'passed', 'inventory'],
            'console failure' => [['console_errors'], ['Uncaught failure'], 'browser-health'],
            'network escaped' => [['external_requests'], ['https://example.com/'], 'browser-health'],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_wrong_observation_is_refused(array $path, mixed $value, string $expected): void
    {
        $capture = self::good();
        $part = &$capture;
        foreach ($path as $key) {
            $part = &$part[$key];
        }
        $part = $value;
        $this->assertContains($expected, array_column(CodeEditorChecks::evaluate($capture, 0)['failures'], 'check'));
    }

    public function test_a_slow_but_correct_megabyte_is_not_a_timing_failure(): void
    {
        $capture = self::good();
        $capture['browsers']['webkit']['large']['timings_ms'] = ['open' => 9999999, 'enter' => 9999999, 'undo' => 9999999];
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_renderer_memory_is_reported_without_a_performance_verdict(): void
    {
        $capture = self::good();
        $memory = ['status' => 'recorded', 'edits' => 100, 'before_bytes' => 1, 'after_bytes' => 9999999999];
        $capture['browsers']['chromium']['renderer_memory'] = $memory;
        $this->assertSame($memory, CodeEditorRunner::observations($capture)['renderer_memory']['chromium']);
        $this->assertSame([], CodeEditorChecks::evaluate($capture, 0)['failures']);
    }

    public function test_missing_receipts_or_failed_process_cannot_pass(): void
    {
        $this->assertNotEmpty(CodeEditorChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(CodeEditorChecks::evaluate(self::good(), 3)['failures']);
    }

    public static function good(): array
    {
        $spec = json_decode((string) file_get_contents(__DIR__.'/../../lanes/code-editor/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);
        $out = ['browsers' => [], 'not_tested' => $spec['not_tested'], 'console_errors' => [], 'external_requests' => [], 'errors' => []];
        foreach ($spec['browsers'] as $browser) {
            $edits = [];
            foreach ($spec['edits'] as $case) {
                $before = ['text' => $case['text'], 'selection' => $case['selection']];
                $after = ['text' => $case['after'], 'selection' => $case['after_selection']];
                $edits[$case['id']] = ['before' => $before, 'after' => $after, 'undo' => $before, 'redo' => $after];
            }
            $caret = array_fill_keys(['nowrap-enter', 'nowrap-tab', 'wrap-enter', 'wrap-tab'], [
                'marker' => ['top' => 300, 'bottom' => 320, 'left' => 120],
                'visible' => ['top' => 20, 'bottom' => 420, 'left' => 60, 'right' => 900],
            ]);
            $lines = (int) config('lab.code_editor.long_lines', 180);
            $seed = implode("\n", array_map(static fn (int $i): string => 'line '.$i.' '.str_repeat('a long tail ', 25), range(0, $lines - 1))).'x';
            foreach ($caret as $id => &$geometry) {
                $text = $seed.(str_ends_with($id, 'enter') ? str_repeat("\n", 6) : '    ');
                $geometry += ['edit' => ['bytes' => strlen($text), 'sha256' => hash('sha256', $text), 'selection' => [strlen($text), strlen($text)]],
                    'wrap' => str_starts_with($id, 'wrap-') ? 'pre-wrap' : 'pre', 'scroll_height' => 4000, 'client_height' => 400];
            }
            unset($geometry);
            $text = str_repeat("plain text line 0123456789\n", 40330);
            $text = substr($text, 0, $spec['large_bytes']);
            $before = ['bytes' => strlen($text), 'sha256' => hash('sha256', $text), 'selection' => [strlen($text), strlen($text)]];
            $after = ['bytes' => strlen($text) + 1, 'sha256' => hash('sha256', $text."\n"), 'selection' => [strlen($text) + 1, strlen($text) + 1]];
            $out['browsers'][$browser] = ['gutter' => CodeEditorGutterFixture::cases($browser), 'edits' => $edits, 'caret' => $caret, 'large' => ['before' => $before, 'after' => $after, 'undo' => $before, 'timings_ms' => ['open' => 1, 'enter' => 1, 'undo' => 1]]];
            if ($browser === 'chromium') {
                $out['browsers'][$browser]['colour'] = CodeEditorColourFixture::cases();
            }
        }

        return $out;
    }
}
