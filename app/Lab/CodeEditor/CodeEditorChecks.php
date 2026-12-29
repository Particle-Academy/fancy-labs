<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

use App\Lab\LaravelHost\StepBook;

final class CodeEditorChecks
{
    public const STEPS = ['inventory', 'chromium.undo', 'chromium.caret', 'chromium.large', 'webkit.undo', 'webkit.caret', 'webkit.large', 'browser-health', 'chromium.gutter', 'chromium.gutter-zoom', 'webkit.gutter', 'webkit.gutter-zoom', 'chromium.colour', 'chromium.colour-0.9', 'chromium.colour-1.1'];

    public static function evaluate(array $capture, int $exit): array
    {
        $spec = json_decode((string) file_get_contents(base_path('lanes/code-editor/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        $book->is('inventory', 'browsers', array_keys(is_array($capture['browsers'] ?? null) ? $capture['browsers'] : []), $spec['browsers'], 'both required browser engines ran');
        $book->is('inventory', 'not tested', $capture['not_tested'] ?? null, $spec['not_tested'], 'Firefox was not tested');
        CodeEditorColourChecks::apply($book, $capture['browsers']['chromium'] ?? [], $spec['colour']);
        foreach ($spec['browsers'] as $browser) {
            if (! is_array($capture['browsers'][$browser] ?? null)) {
                $book->problem('inventory', $browser.' was not tested');
            }
            $observed = $capture['browsers'][$browser] ?? [];
            CodeEditorGutterChecks::apply($book, $browser, is_array($observed) ? $observed : [], $spec['gutter']);
            $book->is($browser.'.undo', 'case inventory', array_keys($observed['edits'] ?? []), array_column($spec['edits'], 'id'), 'every authored edit ran');
            foreach ($spec['edits'] as $case) {
                foreach (['before' => ['text' => $case['text'], 'selection' => $case['selection']],
                    'after' => ['text' => $case['after'], 'selection' => $case['after_selection']],
                    'undo' => ['text' => $case['text'], 'selection' => $case['selection']],
                    'redo' => ['text' => $case['after'], 'selection' => $case['after_selection']]] as $phase => $expected) {
                    $book->is($browser.'.undo', $case['id'].' '.$phase, $observed['edits'][$case['id']][$phase] ?? null, $expected, 'real keys preserve text and selection');
                }
            }
            $book->is($browser.'.caret', 'case inventory', array_keys($observed['caret'] ?? []), ['nowrap-enter', 'nowrap-tab', 'wrap-enter', 'wrap-tab'], 'both edits ran with wrap on and off');
            foreach (['nowrap-enter', 'nowrap-tab', 'wrap-enter', 'wrap-tab'] as $id) {
                $o = $observed['caret'][$id] ?? [];
                $wrap = str_starts_with($id, 'wrap-');
                $book->is($browser.'.caret', $id.' wrap mode', in_array($o['wrap'] ?? null, $wrap ? ['pre-wrap', 'break-spaces'] : ['pre', 'nowrap'], true), true, 'the actual textarea uses the requested wrap mode');
                $seed = self::longText().(str_ends_with($id, 'enter') ? str_repeat("\n", 6) : '    ');
                $length = strlen($seed);
                $book->is($browser.'.caret', $id.' edit', $o['edit'] ?? null, ['bytes' => $length, 'sha256' => hash('sha256', $seed), 'selection' => [$length, $length]], 'the real key edits happened at the long-file end');
                $height = $o['scroll_height'] ?? null;
                $client = $o['client_height'] ?? null;
                if (! is_numeric($height) || ! is_numeric($client) || ! is_finite((float) $height) || ! is_finite((float) $client) || $client <= 0 || $height <= $client) {
                    $book->problem($browser.'.caret', $id.' did not exercise a file taller than the editor viewport');
                }

                $numbers = [];
                foreach (['marker' => ['top', 'bottom', 'left'], 'visible' => ['top', 'bottom', 'left', 'right']] as $part => $keys) {
                    foreach ($keys as $key) {
                        $v = $o[$part][$key] ?? null;
                        if (! is_numeric($v) || ! is_finite((float) $v)) {
                            $book->problem($browser.'.caret', $id.' missing finite '.$part.'.'.$key);
                        } else {
                            $numbers[$part][$key] = (float) $v;
                        }
                    }
                }
                if (count($numbers['marker'] ?? []) === 3 && count($numbers['visible'] ?? []) === 4) {
                    $m = $numbers['marker'];
                    $v = $numbers['visible'];
                    $t = (float) config('lab.code_editor.caret_tolerance_px', 4);
                    if (! is_finite($t) || $t < 0) {
                        $book->problem($browser.'.caret', 'Invalid configured caret tolerance.');

                        continue;
                    }
                    if ($m['bottom'] <= $m['top'] || $v['bottom'] <= $v['top'] || $v['right'] <= $v['left']
                        || $m['top'] < $v['top'] - $t || $m['bottom'] > $v['bottom'] + $t || $m['left'] < $v['left'] - $t || $m['left'] > $v['right'] + $t) {
                        $book->problem($browser.'.caret', $id.' cursor line is outside the visible editor');
                    }
                }
            }
            $bytes = $spec['large_bytes'];
            $block = "plain text line 0123456789\n";
            $text = substr(str_repeat($block, (int) ceil($bytes / strlen($block))), 0, $bytes);
            foreach (['before' => $text, 'after' => $text."\n", 'undo' => $text] as $phase => $value) {
                $length = strlen($value);
                $book->is($browser.'.large', $phase, $observed['large'][$phase] ?? null,
                    ['bytes' => $length, 'sha256' => hash('sha256', $value), 'selection' => [$length, $length]], 'all megabyte bytes and the cursor are correct');
            }
            foreach (['open', 'enter', 'undo'] as $phase) {
                $time = $observed['large']['timings_ms'][$phase] ?? null;
                if (! is_numeric($time) || ! is_finite((float) $time) || $time < 0) {
                    $book->problem($browser.'.large', $phase.' timing was not recorded');
                }
            }
        }
        $book->is('browser-health', 'driver exit', $exit, 0, 'the finite driver finished');
        $book->is('browser-health', 'console', $capture['console_errors'] ?? null, [], 'no browser errors');
        $book->is('browser-health', 'external requests', $capture['external_requests'] ?? null, [], 'only the isolated loopback host was used');

        return $book->result((array) ($capture['errors'] ?? []));
    }

    public static function longText(): string
    {
        $lines = [];
        for ($i = 0; $i < (int) config('lab.code_editor.long_lines', 180); $i++) {
            $lines[] = 'line '.$i.' '.str_repeat('a long tail ', 25);
        }

        return implode("\n", $lines).'x';
    }
}
