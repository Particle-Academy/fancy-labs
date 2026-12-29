<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

use App\Lab\LaravelHost\StepBook;

/** Derive visible rows from the textarea, never the editor's line-height or claimed verdict. */
final class CodeEditorGutterChecks
{
    public static function apply(StepBook $book, string $browser, array $capture, array $spec): void
    {
        $cases = is_array($capture['gutter'] ?? null) ? $capture['gutter'] : [];
        foreach (['normal' => 1.0, 'zoom-0.9' => 0.9, 'zoom-1.1' => 1.1] as $id => $zoom) {
            $step = $browser.($id === 'normal' ? '.gutter' : '.gutter-zoom');
            $book->look($step);
            $o = is_array($cases[$id] ?? null) ? $cases[$id] : [];
            $lines = $browser === 'webkit' && $id !== 'normal' ? $spec['webkit_zoom_lines'] : $spec['lines'];
            $book->is($step, $id.' line count', $o['lines'] ?? null, $lines, 'the required long plaintext file ran');
            $book->is($step, $id.' bytes', $o['text_bytes'] ?? null, 2 * $lines - 1, 'the complete authored text was present');
            $book->is($step, $id.' text', $o['text_sha256'] ?? null, hash('sha256', str_repeat("a\n", $lines - 1).'a'), 'the native textarea contains every authored line');
            $book->is($step, $id.' wrap', in_array($o['wrap'] ?? null, ['pre', 'nowrap'], true), true, 'one input line occupies one native row');
            $values = [];
            foreach (['zoom', 'panel_height', 'padding_top', 'padding_bottom', 'extent_at_zero_height'] as $key) {
                if (! self::finite($o[$key] ?? null)) {
                    $book->problem($step, $id.' has no finite '.$key);
                } else {
                    $values[$key] = (float) $o[$key];
                }
            }
            if (count($values) !== 5) {
                continue;
            }
            if (abs($values['zoom'] - $zoom) > 0.000001 || abs($values['panel_height'] - $spec['panel_height']) > 0.1
                || $values['padding_top'] < 0 || $values['padding_bottom'] < 0) {
                $book->problem($step, $id.' did not use the authored CSS zoom and fractional panel height');

                continue;
            }
            $row = ($values['extent_at_zero_height'] - $values['padding_top'] - $values['padding_bottom']) / $lines;
            if (! is_finite($row) || $row <= 0) {
                $book->problem($step, $id.' has no positive measured native row height');

                continue;
            }
            $stops = is_array($o['stops'] ?? null) ? $o['stops'] : [];
            $targets = [1, intdiv($lines, 4), intdiv($lines, 2) - 100, intdiv(3 * $lines, 4), $lines];
            $book->is($step, $id.' scroll inventory', array_column($stops, 'target'), $targets, 'all five authored scroll positions ran');
            foreach ($stops as $index => $stop) {
                if (! is_array($stop) || ! self::finite($stop['textarea_top'] ?? null) || ! self::finite($stop['visible_top'] ?? null)
                    || ! self::finite($stop['visible_bottom'] ?? null) || $stop['visible_bottom'] <= $stop['visible_top']) {
                    $book->problem($step, $id.' stop '.$index.' has no visible textarea geometry');

                    continue;
                }
                $top = (float) $stop['textarea_top'];
                $first = max(1, (int) floor((($stop['visible_top'] - $top) / $zoom - $values['padding_top']) / $row) + 1);
                $last = min($lines, (int) ceil((($stop['visible_bottom'] - $top) / $zoom - $values['padding_top']) / $row));
                $limit = (int) config('lab.code_editor.max_gutter_rows', 256);
                $numbers = $stop['numbers'] ?? null;
                if ($limit < 1 || $last < $first || $last - $first + 1 > $limit || ! is_array($numbers) || ! array_is_list($numbers) || count($numbers) > $limit) {
                    $book->problem($step, $id.' stop '.$index.' has an invalid or unbounded gutter inventory');

                    continue;
                }
                if (($targets[$index] ?? null) < $first || ($targets[$index] ?? null) > $last) {
                    $book->problem($step, $id.' stop '.$index.' did not reach its target line');
                }
                $byLine = [];
                foreach ($numbers as $number) {
                    if (is_array($number) && is_string($number['line'] ?? null) && ctype_digit($number['line'])) {
                        $byLine[$number['line']][] = $number;
                    }
                }
                for ($n = $first; $n <= $last; $n++) {
                    $book->look($step);
                    $matches = $byLine[$n] ?? [];
                    if (count($matches) !== 1 || ($matches[0]['text'] ?? null) !== (string) $n || ! self::finite($matches[0]['top'] ?? null)) {
                        $book->problem($step, $id.' line '.$n.' has no unique correctly labelled gutter number');

                        continue;
                    }
                    $error = abs(($matches[0]['top'] - $top) / $zoom - $values['padding_top'] - ($n - 1) * $row);
                    // Cancelled million-pixel offsets can leave sub-micro-pixel floating noise.
                    if (round($error, 6) > $spec['tolerance_css_px']) {
                        $book->problem($step, $id.' line '.$n.' is misaligned by '.round($error, 3).' CSS px');
                    }
                }
            }
        }
        $book->is($browser.'.gutter-zoom', 'case inventory', array_keys($cases), ['normal', 'zoom-0.9', 'zoom-1.1'], 'every required zoom case was measured');
    }

    private static function finite(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }
}
