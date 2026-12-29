<?php

declare(strict_types=1);

namespace LabChartMail;

use RuntimeException;

/** GD is the independent decoder; no package-under-test parsing or geometry is used. */
final class Png
{
    public static function measure(string $bytes, array $settings, bool $line): array
    {
        $size = @getimagesizefromstring($bytes);
        $width = (int) round($settings['width'] * $settings['density']);
        $height = (int) round($settings['height'] * $settings['density']);
        if ($size === false || [$size[0], $size[1], $size[2]] !== [$width, $height, IMAGETYPE_PNG]
            || $width * $height > $settings['max_decode_pixels']) {
            throw new RuntimeException('PNG dimensions/type differ from width times density or exceed the decoding bound.');
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException('GD could not decode the chart PNG.');
        }
        try {
            $columns = [];
            for ($x = 0; $x < $width; $x++) {
                $top = $bottom = null;
                for ($y = 0; $y < $height; $y++) {
                    if ((imagecolorat($image, $x, $y) & 0xFFFFFF) !== 0xD12B8A) {
                        continue;
                    }
                    // A differently coloured line/dot can cross the rectangle's interior.
                    // These authored cases have no legend: the outermost bar pixels define its envelope.
                    $top ??= $y;
                    $bottom = $y;
                }
                $columns[$x] = $top !== null && $bottom - $top >= $settings['min_bar_height_px'] ? [$top, $bottom] : null;
            }
            $bars = [];
            $open = null;
            foreach ([...$columns, null] as $x => $range) {
                if ($open !== null && ($range === null || abs($range[0] - $open[1]) > 2 || abs($range[1] - $open[3]) > 2)) {
                    if ($settings['min_bar_width_px'] <= $open[2] - $open[0]) {
                        $bars[] = $open;
                    }
                    $open = null;
                }
                if ($range !== null) {
                    $open = $open === null ? [$x, $range[0], $x, $range[1]] : [$open[0], min($open[1], $range[0]), $x, max($open[3], $range[1])];
                }
            }
            if (count($bars) !== 3) {
                throw new RuntimeException('Expected three nonzero bars and one retained missing slot.');
            }
            $heights = array_map(static fn (array $b): int => $b[3] - $b[1] + 1, $bars);
            $centres = array_map(static fn (array $b): float => ($b[0] + $b[2]) / 2, $bars);
            $spacing = $centres[1] - $centres[0];
            if ($spacing <= 0 || abs($heights[0] / $heights[2] - 10 / 40) > $settings['ratio_tolerance']
                || abs($heights[1] / $heights[2] - 20 / 40) > $settings['ratio_tolerance']
                || abs(($centres[2] - $centres[0]) / $spacing - 3) > $settings['slot_tolerance']
                || max(array_column($bars, 3)) - min(array_column($bars, 3)) > $settings['baseline_tolerance_px']) {
                throw new RuntimeException('Decoded bar heights or missing category position differ from the authored values.');
            }
            $lineCounts = [];
            if ($line) {
                $baseline = $bars[2][3];
                $top = max(0, (int) floor($baseline - $heights[2] * 1.3));
                foreach ([1, 2, 3] as $slot) {
                    $x = (int) round($centres[0] + $spacing * $slot);
                    $ys = [];
                    for ($dx = -2; $dx <= 2; $dx++) {
                        for ($y = $top; $y <= min($height - 1, $baseline + 3); $y++) {
                            if ((imagecolorat($image, max(0, min($width - 1, $x + $dx)), $y) & 0xFFFFFF) === 0x168F45) {
                                $ys[] = $y;
                            }
                        }
                    }
                    $lineCounts[$slot] = count($ys);
                    if ($slot === 1 && $ys !== []) {
                        throw new RuntimeException('Missing line value was drawn as zero or connected across its gap.');
                    }
                    if ($slot > 1 && ($ys === [] || abs(($baseline - array_sum($ys) / count($ys)) / $heights[2] - ($slot === 2 ? 25 / 40 : 35 / 40)) > $settings['ratio_tolerance'])) {
                        throw new RuntimeException('Line values do not share the bar scale, or the real line is absent.');
                    }
                }
            }

            return ['width' => $width, 'height' => $height, 'bars' => $bars, 'heights' => $heights, 'line_pixels' => $lineCounts];
        } finally {
            imagedestroy($image);
        }
    }
}
