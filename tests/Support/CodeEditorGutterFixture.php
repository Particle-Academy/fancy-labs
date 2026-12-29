<?php

declare(strict_types=1);

namespace Tests\Support;

/** Hand-authored geometry model: native rows are 20.75 px, not the CSS line-height. */
final class CodeEditorGutterFixture
{
    public static function cases(string $browser): array
    {
        $cases = [];
        foreach ([1.0, 0.9, 1.1] as $zoom) {
            $lines = $browser === 'webkit' && $zoom !== 1.0 ? 20000 : 200000;
            $id = $zoom === 1.0 ? 'normal' : 'zoom-'.$zoom;
            $row = 20.75;
            $full = 20 + $row * $lines;
            $stops = [];
            foreach ([1, $lines / 4, $lines / 2 - 100, 3 * $lines / 4, $lines] as $target) {
                $scroll = max(0, min(($target - 17) * $row, $full - 669.5));
                $top = 20 - $scroll * $zoom;
                $first = max(1, (int) floor(((20 - $top) / $zoom - 10) / $row) + 1);
                $last = min($lines, (int) ceil(((20 + 669.5 * $zoom - $top) / $zoom - 10) / $row));
                $numbers = [];
                for ($n = $first; $n <= $last; $n++) {
                    $numbers[] = ['line' => (string) $n, 'text' => (string) $n, 'top' => $top + (10 + ($n - 1) * $row) * $zoom];
                }
                $stops[] = ['target' => (int) $target, 'textarea_top' => $top, 'visible_top' => 20, 'visible_bottom' => 20 + 669.5 * $zoom, 'numbers' => $numbers];
            }
            $cases[$id] = ['lines' => $lines, 'zoom' => $zoom, 'panel_height' => 669.5, 'padding_top' => 10, 'padding_bottom' => 10,
                'extent_at_zero_height' => $full, 'text_bytes' => 2 * $lines - 1, 'text_sha256' => hash('sha256', str_repeat("a\n", $lines - 1).'a'),
                'wrap' => 'pre', 'computed_line_height' => '13px', 'stops' => $stops];
        }

        return $cases;
    }
}
