<?php

declare(strict_types=1);

namespace Tests\Support;

/** Authored geometry, independent of the browser's measurements and verdict. */
final class CodeEditorColourFixture
{
    public static function line(int $line): string
    {
        return sprintf('const line%05d = "blue";', $line);
    }

    public static function text(): string
    {
        static $text = null;

        return $text ??= implode("\n", array_map(self::line(...), range(1, 20000)));
    }

    public static function cases(): array
    {
        $cases = [];
        foreach ([1.0, 0.9, 1.1] as $zoom) {
            $row = 20.75;
            $stops = [];
            foreach ([1, 10000, 20000] as $target) {
                $scroll = max(0, min(($target - 17) * $row, 20 + 20000 * $row - 669.5));
                $top = 20 - $scroll * $zoom;
                $first = max(1, (int) ceil(((20 - $top) / $zoom - 10) / $row) + 1);
                $last = min(20000, (int) floor(((20 + 669.5 * $zoom - $top) / $zoom - 10) / $row));
                $text = [];
                for ($line = $first; $line <= $last; $line++) {
                    $y = $top + (10 + ($line - 1) * $row) * $zoom;
                    $text[] = ['line' => (string) $line, 'text' => self::line($line), 'top' => $y + 2 * $zoom,
                        'bottom' => $y + ($row - 2) * $zoom, 'colors' => ['rgb(10, 20, 30)', 'rgb(40, 50, 60)']];
                }
                $bands = [];
                foreach ([1, 9999, 10000, 10001, 20000] as $line) {
                    $y = $top + (10 + ($line - 1) * $row) * $zoom;
                    $bands[] = ['line' => (string) $line, 'top' => $y, 'bottom' => $y + $row * $zoom,
                        'background' => 'rgb(100, 120, 140)', 'opacity' => 0.55];
                }
                $stops[] = ['target' => $target, 'textarea_top' => $top, 'visible_top' => 20,
                    'visible_bottom' => 20 + 669.5 * $zoom, 'text' => $text, 'bands' => $bands];
            }
            $value = self::text();
            $cases[$zoom === 1.0 ? 'normal' : 'zoom-'.$zoom] = ['lines' => 20000, 'language' => 'javascript', 'zoom' => $zoom,
                'panel_height' => 669.5, 'padding_top' => 10, 'padding_bottom' => 10, 'extent_at_zero_height' => 415020,
                'text_bytes' => strlen($value), 'text_sha256' => hash('sha256', $value), 'wrap' => 'pre', 'stops' => $stops];
        }

        return $cases;
    }
}
