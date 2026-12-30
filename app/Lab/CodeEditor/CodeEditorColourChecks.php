<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

use App\Lab\LaravelHost\StepBook;

final class CodeEditorColourChecks
{
    public static function line(int $line): string
    {
        return sprintf('const line%05d = "blue";', $line);
    }

    public static function apply(StepBook $book, array $capture, array $spec): void
    {
        $cases = is_array($capture['colour'] ?? null) ? $capture['colour'] : [];
        $extra = array_diff(array_keys($cases), ['normal', 'zoom-0.9', 'zoom-1.1']);
        $book->is('chromium.colour', 'colour case inventory', $extra, [], 'only the three authored zoom cases were measured');
        $text = implode("\n", array_map(self::line(...), range(1, $spec['lines'])));
        foreach (['normal' => 1.0, 'zoom-0.9' => 0.9, 'zoom-1.1' => 1.1] as $id => $zoom) {
            $step = 'chromium.colour'.($id === 'normal' ? '' : '-'.$zoom);
            $book->look($step);
            $o = is_array($cases[$id] ?? null) ? $cases[$id] : [];
            foreach (['lines' => $spec['lines'], 'language' => 'javascript', 'text_bytes' => strlen($text), 'text_sha256' => hash('sha256', $text)] as $key => $expected) {
                $book->is($step, $id.' '.$key, $o[$key] ?? null, $expected, 'the complete authored JavaScript was present');
            }
            $book->is($step, $id.' nowrap', in_array($o['wrap'] ?? null, ['pre', 'nowrap'], true), true, 'one input line occupies one native row');
            $values = [];
            foreach (['zoom', 'panel_height', 'padding_top', 'padding_bottom', 'extent_at_zero_height'] as $key) {
                if (self::finite($o[$key] ?? null)) {
                    $values[$key] = (float) $o[$key];
                }
            }
            if (count($values) !== 5 || abs($values['zoom'] - $zoom) > 0.000001 || abs($values['panel_height'] - $spec['panel_height']) > 0.1
                || $values['padding_top'] < 0 || $values['padding_bottom'] < 0) {
                $book->problem($step, $id.' has no authored finite native textarea geometry');

                continue;
            }
            $row = ($values['extent_at_zero_height'] - $values['padding_top'] - $values['padding_bottom']) / $spec['lines'];
            if (! is_finite($row) || $row <= 0) {
                $book->problem($step, $id.' has no positive measured native row height');

                continue;
            }
            $stops = is_array($o['stops'] ?? null) ? $o['stops'] : [];
            $targets = [1, intdiv($spec['lines'], 2), $spec['lines']];
            $book->is($step, $id.' scroll inventory', array_column($stops, 'target'), $targets, 'start, middle and end were measured');
            foreach ($stops as $index => $stop) {
                if (! is_array($stop) || ! self::finite($stop['textarea_top'] ?? null) || ! self::finite($stop['visible_top'] ?? null)
                    || ! self::finite($stop['visible_bottom'] ?? null) || $stop['visible_bottom'] <= $stop['visible_top']) {
                    $book->problem($step, $id.' has no visible clipping rectangle');

                    continue;
                }
                $top = $stop['textarea_top'];
                // Text glyphs in a partly clipped row can be outside the frame; require every complete native row.
                $first = max(1, (int) ceil((($stop['visible_top'] - $top) / $zoom - $values['padding_top']) / $row) + 1);
                $last = min($spec['lines'], (int) floor((($stop['visible_bottom'] - $top) / $zoom - $values['padding_top']) / $row));
                $visibleFirst = max(1, (int) floor((($stop['visible_top'] - $top) / $zoom - $values['padding_top']) / $row) + 1);
                $visibleLast = min($spec['lines'], (int) ceil((($stop['visible_bottom'] - $top) / $zoom - $values['padding_top']) / $row));
                $limit = (int) config('lab.code_editor.max_gutter_rows', 256);
                $drawn = $stop['text'] ?? null;
                $bands = $stop['bands'] ?? null;
                if ($limit < 1 || $last < $first || $last - $first + 1 > $limit || ! is_array($drawn) || ! array_is_list($drawn) || count($drawn) > $limit
                    || ! is_array($bands) || ! array_is_list($bands) || count($bands) > $limit) {
                    $book->problem($step, $id.' has an invalid or unbounded coloured-layer inventory');

                    continue;
                }
                if (($targets[$index] ?? null) < $first || ($targets[$index] ?? null) > $last) {
                    $book->problem($step, $id.' did not reach the authored target row');
                }
                $byLine = [];
                foreach (self::visible($book, $step, $id, $drawn, $stop) as $item) {
                    $label = $item['line'] ?? null;
                    if (! is_string($label) || preg_match('/^[1-9][0-9]*$/D', $label) !== 1 || (int) $label < $visibleFirst || (int) $label > $visibleLast) {
                        $book->problem($step, $id.' has unexpected visible coloured text');

                        continue;
                    }
                    $byLine[$label][] = $item;
                }
                for ($line = $first; $line <= $last; $line++) {
                    if (! isset($byLine[$line])) {
                        $book->problem($step, $id.' line '.$line.' has no actual syntax-coloured text range');
                    }
                }
                // Partly clipped glyphs are optional, but any glyph actually drawn must belong to its native row.
                foreach ($byLine as $line => $matches) {
                    $book->look($step);
                    $item = $matches[0] ?? [];
                    $colors = $item['colors'] ?? null;
                    if (count($matches) !== 1 || ($item['text'] ?? null) !== self::line($line)
                        || ! self::finite($item['top'] ?? null) || ! self::finite($item['bottom'] ?? null) || $item['bottom'] <= $item['top']
                        || ! is_array($colors) || count(array_unique(array_filter($colors, self::visibleColor(...)))) < 2) {
                        $book->problem($step, $id.' line '.$line.' has no unique actual syntax-coloured text range');

                        continue;
                    }
                    $centre = (($item['top'] + $item['bottom']) / 2 - $top) / $zoom;
                    $expected = $values['padding_top'] + ($line - 0.5) * $row;
                    if (round(abs($centre - $expected), 6) > $spec['tolerance_css_px']) {
                        $book->problem($step, $id.' coloured text line '.$line.' is misaligned with its native textarea row');
                    }
                }
                // Judge geometry before labels: only truly offscreen estimates are unjudged; partly clipped rows are checked.
                $visibleBands = self::visible($book, $step, $id, $bands, $stop);
                $wantedBands = array_values(array_filter($spec['highlight_lines'], static fn (int $line): bool => $line >= $visibleFirst && $line <= $visibleLast));
                $book->is($step, $id.' highlight inventory', array_column($visibleBands, 'line'), array_map(strval(...), $wantedBands), 'every visible authored highlight band was measured');
                foreach ($visibleBands as $band) {
                    $line = (int) ($band['line'] ?? 0);
                    if (! in_array($line, $spec['highlight_lines'], true) || ! self::finite($band['top'] ?? null) || ! self::finite($band['bottom'] ?? null)
                        || $band['bottom'] <= $band['top'] || ! self::finite($band['opacity'] ?? null) || $band['opacity'] <= 0 || $band['opacity'] > 1
                        || ! self::visibleColor($band['background'] ?? null)) {
                        $book->problem($step, $id.' has no visible authored highlight band');

                        continue;
                    }
                    $expected = $values['padding_top'] + ($line - 1) * $row;
                    if (round(abs(($band['top'] - $top) / $zoom - $expected), 6) > $spec['tolerance_css_px']
                        || round(abs(($band['bottom'] - $top) / $zoom - $expected - $row), 6) > $spec['tolerance_css_px']) {
                        $book->problem($step, $id.' highlight line '.$line.' is misaligned with its native textarea row');
                    }
                }
            }
        }
    }

    private static function visible(StepBook $book, string $step, string $id, array $items, array $stop): array
    {
        $visible = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! self::finite($item['top'] ?? null) || ! self::finite($item['bottom'] ?? null) || $item['bottom'] <= $item['top']) {
                $book->problem($step, $id.' has an unmeasured coloured-layer rectangle');

                continue;
            }
            if ($item['bottom'] > $stop['visible_top'] && $item['top'] < $stop['visible_bottom']) {
                $visible[] = $item;
            }
        }

        return $visible;
    }

    private static function finite(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function visibleColor(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:rgb|rgba|color)\(/D', $value) === 1
            && ! (str_starts_with($value, 'rgba(') && preg_match('/,\s*0(?:\.0*)?\s*\)$/D', $value) === 1)
            && preg_match('/\/\s*0(?:\.0*)?\s*\)$/D', $value) !== 1;
    }
}
