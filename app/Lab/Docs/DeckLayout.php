<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Where everything on a slide actually IS, read from the bytes.
 *
 * ## Why this exists
 *
 * A composition trial asks spatial questions: is the headline pushed off-axis,
 * is the largest type at least three times the smallest, does an accent shape
 * overlap a text block and sit in front of it. The evidence reader answered
 * none of them. It reported that a deck had "shapes: 7" and which fonts were in
 * the theme, and the semantic reviewer — correctly — returned UNKNOWN: "the
 * observations give no positional, sizing, or z-order data".
 *
 * Every one of those answers was in the file. `<a:off>` and `<a:ext>` give each
 * shape's box, `sz` on a run gives its size in hundredths of a point, and
 * document order in `<p:spTree>` IS the stacking order. The reader was throwing
 * the composition away and keeping the inventory.
 *
 * ## Fractions of the slide, because that is the brief's vocabulary
 *
 * dark-slide authors positions as 0..1 fractions of the slide
 * (`DarkSlide\Helpers\Emu::toFracX`), so a brief says "x not a multiple of
 * 0.05" and "a rule under 1% tall". Reporting EMU would make the reviewer do
 * the conversion; reporting fractions lets it compare directly. The slide size
 * is read from `presentation.xml` rather than assumed, because a deck is not
 * obliged to be the 16:9 default.
 *
 * ## Measurements, still not a score
 *
 * Overlaps, the size ratio and edge bleeds are derived here rather than left to
 * the reviewer, and that is deliberate: a language model is unreliable at
 * bounding-box arithmetic over a list of eight rectangles, and a verdict that
 * rests on a miscalculated intersection is confidently wrong. These are
 * geometry, not judgement — whether an overlap is *intentional depth* is still
 * the reviewer's call.
 *
 * ## What the file cannot tell you, stated rather than implied
 *
 * - OOXML has **no z attribute**. Stacking is document order. So "z was
 *   explicitly set" is unobservable from an artifact — only the resulting order
 *   is. A brief expecting the former cannot be verified by reading, and the
 *   reviewer is told so.
 * - A box is not its glyphs. A text box can be far larger than the text in it,
 *   so an overlap of BOXES is not proof the visible letters touch.
 */
final class DeckLayout
{
    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    /** A box thinner than this fraction of the slide reads as a rule, not a panel. */
    public const THIN = 0.01;

    /** The grid a brief is likely to snap to. Used only to report off-grid placement. */
    public const GRID = 0.05;

    /**
     * @param  list<array<string,mixed>>  $slides  one list of elements per slide
     */
    private function __construct(
        public readonly int $slideWidth,
        public readonly int $slideHeight,
        public readonly array $slides,
    ) {}

    /**
     * @param  array<string,string>  $parts  the unzipped package
     */
    public static function read(array $parts): self
    {
        [$width, $height] = self::slideSize($parts['ppt/presentation.xml'] ?? '');

        $slideNames = array_values(array_filter(
            array_keys($parts),
            static fn (string $n): bool => preg_match('/^ppt\/slides\/slide\d+\.xml$/', $n) === 1,
        ));

        // Numeric, not lexical: slide10 must follow slide9, not slide1.
        usort($slideNames, static fn (string $a, string $b): int => self::slideNumber($a) <=> self::slideNumber($b));

        $slides = [];

        foreach ($slideNames as $name) {
            $slides[] = self::elements($parts[$name], $width, $height);
        }

        return new self($width, $height, $slides);
    }

    /**
     * The reviewer-facing lines for every slide.
     *
     * @return list<string>
     */
    public function observations(): array
    {
        $lines = [sprintf(
            'slide size: %d x %d EMU (%.2f in x %.2f in); every position below is a FRACTION of the slide, 0..1',
            $this->slideWidth,
            $this->slideHeight,
            $this->slideWidth / 914400,
            $this->slideHeight / 914400,
        )];

        foreach ($this->slides as $index => $elements) {
            $n = $index + 1;

            if ($elements === []) {
                $lines[] = "slide {$n}: no positioned elements";

                continue;
            }

            $lines[] = "slide {$n} layout, listed BACK to FRONT (document order is the stacking order):";

            foreach ($elements as $e) {
                $lines[] = '  '.self::describeElement($e);
            }

            foreach (self::measurements($elements) as $line) {
                $lines[] = "slide {$n}: {$line}";
            }
        }

        $lines[] = 'stacking: OOXML stores no z value — only document order — so the file shows WHICH element is in front, never whether a z was explicitly set';

        return $lines;
    }

    /** @return array{int,int} */
    private static function slideSize(string $presentation): array
    {
        if (preg_match('/<p:sldSz[^>]*\bcx="(\d+)"[^>]*\bcy="(\d+)"/', $presentation, $m) === 1) {
            return [(int) $m[1], (int) $m[2]];
        }

        // The default the writer uses. Stated as an assumption in the output
        // would be better than silent, but a `.pptx` with no `sldSz` is not
        // one PowerPoint will open, so this is a fallback for malformed input.
        return [9144000, 5143500];
    }

    private static function slideNumber(string $name): int
    {
        return (int) preg_replace('/\D/', '', $name);
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function elements(string $xml, int $width, int $height): array
    {
        if (trim($xml) === '') {
            return [];
        }

        $doc = new DOMDocument;

        if (@$doc->loadXML($xml) === false) {
            return [];
        }

        $xp = new DOMXPath($doc);
        $xp->registerNamespace('a', self::NS_A);
        $xp->registerNamespace('p', self::NS_P);

        $out = [];
        $order = 0;

        // Direct children of the tree, in document order. The group's own
        // `<p:grpSpPr>` carries a zero-size transform of its own and is NOT an
        // element — reading every `<a:xfrm>` in the file reports a phantom
        // 0x0 shape at the origin on every slide.
        foreach ($xp->query('/p:sld/p:cSld/p:spTree/*') as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $kind = match ($node->localName) {
                'sp' => 'shape',
                'cxnSp' => 'connector',
                'pic' => 'picture',
                'graphicFrame' => 'frame',
                'grpSp' => 'group',
                default => null,
            };

            if ($kind === null) {
                continue;
            }

            $off = $xp->query('.//a:off', $node)->item(0);
            $ext = $xp->query('.//a:ext[@cx]', $node)->item(0);

            if (! $off instanceof DOMElement || ! $ext instanceof DOMElement) {
                continue;
            }

            $x = (int) $off->getAttribute('x');
            $y = (int) $off->getAttribute('y');
            $cx = (int) $ext->getAttribute('cx');
            $cy = (int) $ext->getAttribute('cy');

            $name = (string) ($xp->query('.//p:cNvPr', $node)->item(0)?->getAttribute('name') ?? '');
            $geometry = (string) ($xp->query('.//a:prstGeom', $node)->item(0)?->getAttribute('prst') ?? '');
            $isTextBox = $xp->query('.//p:cNvSpPr[@txBox="1"]', $node)->length > 0;

            $text = trim(implode(' ', array_map(
                static fn ($t): string => (string) $t->textContent,
                iterator_to_array($xp->query('.//a:t', $node)),
            )));

            $sizes = [];
            foreach ($xp->query('.//a:rPr[@sz]', $node) as $rPr) {
                $sizes[] = ((int) $rPr->getAttribute('sz')) / 100;
            }

            $faces = [];
            foreach ($xp->query('.//a:rPr/a:latin[@typeface]', $node) as $latin) {
                $faces[] = (string) $latin->getAttribute('typeface');
            }

            $align = (string) ($xp->query('.//a:pPr[@algn]', $node)->item(0)?->getAttribute('algn') ?? '');

            $out[] = [
                'order' => ++$order,
                'kind' => $kind,
                'name' => $name,
                'geometry' => $geometry,
                'isText' => $text !== '' || $isTextBox,
                'text' => $text,
                'sizes' => array_values(array_unique($sizes)),
                'faces' => array_values(array_unique($faces)),
                'align' => $align,
                'emu' => ['x' => $x, 'y' => $y, 'cx' => $cx, 'cy' => $cy],
                'x' => $width === 0 ? 0.0 : $x / $width,
                'y' => $height === 0 ? 0.0 : $y / $height,
                'w' => $width === 0 ? 0.0 : $cx / $width,
                'h' => $height === 0 ? 0.0 : $cy / $height,
            ];
        }

        return $out;
    }

    /** @param array<string,mixed> $e */
    private static function describeElement(array $e): string
    {
        $label = $e['name'] !== '' ? "'{$e['name']}'" : '(unnamed)';
        $what = $e['isText'] ? 'text' : ($e['geometry'] !== '' ? $e['geometry'] : $e['kind']);

        $parts = [sprintf('#%d %s %s', $e['order'], $what, $label)];

        if ($e['text'] !== '') {
            $excerpt = mb_strlen($e['text']) > 40 ? mb_substr($e['text'], 0, 37).'...' : $e['text'];
            $parts[] = '"'.$excerpt.'"';
        }

        if ($e['sizes'] !== []) {
            $parts[] = implode('/', array_map(self::pt(...), $e['sizes']));
        }

        if ($e['faces'] !== []) {
            $parts[] = implode('/', $e['faces']);
        }

        if ($e['align'] !== '') {
            $parts[] = self::alignment($e['align']);
        }

        $parts[] = sprintf('x %.3f y %.3f w %.3f h %.3f', $e['x'], $e['y'], $e['w'], $e['h']);

        $notes = [];

        if (min($e['w'], $e['h']) > 0 && min($e['w'], $e['h']) <= self::THIN) {
            $notes[] = 'thin — reads as a rule';
        }

        if (self::entirelyOffSlide($e)) {
            // The one that matters most. A box wholly outside the slide is not
            // a bold layout choice; it is content nobody will ever see.
            $notes[] = 'ENTIRELY OFF THE SLIDE — not visible';
        } elseif ($edges = self::bleeds($e)) {
            $notes[] = 'crosses the '.implode(' and ', $edges).' edge';
        }

        if ($notes !== []) {
            $parts[] = '['.implode('; ', $notes).']';
        }

        return implode('  ', $parts);
    }

    /**
     * Geometry derived from the element list. Measurements, not judgements.
     *
     * @param  list<array<string,mixed>>  $elements
     * @return list<string>
     */
    private static function measurements(array $elements): array
    {
        $lines = [];

        $sizes = array_merge(...array_map(static fn (array $e): array => $e['sizes'], $elements));
        $sizes = array_values(array_unique($sizes));
        rsort($sizes);

        if ($sizes === []) {
            $lines[] = 'no explicit type sizes on any run (every run inherits its size)';
        } else {
            $lines[] = 'distinct type sizes, largest first: '.implode(', ', array_map(self::pt(...), $sizes));

            if (count($sizes) > 1) {
                $lines[] = sprintf(
                    'largest to smallest type ratio: %.1fx (%s / %s)',
                    $sizes[0] / end($sizes),
                    self::pt($sizes[0]),
                    self::pt(end($sizes)),
                );
            }
        }

        $shapes = array_values(array_filter(
            array_unique(array_map(static fn (array $e): string => $e['geometry'], $elements)),
            static fn (string $g): bool => $g !== '' && $g !== 'rect',
        ));

        $lines[] = $shapes === []
            ? 'no non-rectangular preset shapes'
            : 'non-rectangular preset shapes: '.implode(', ', $shapes);

        $overlaps = self::overlaps($elements);

        if ($overlaps === []) {
            $lines[] = 'no two element bounding boxes overlap';
        } else {
            foreach ($overlaps as $line) {
                $lines[] = $line;
            }
        }

        $offGrid = array_values(array_filter($elements, self::offGrid(...)));
        $lines[] = sprintf(
            '%d of %d elements have x or y off the %.2f grid%s',
            count($offGrid),
            count($elements),
            self::GRID,
            $offGrid === [] ? '' : ': '.implode(', ', array_map(static fn (array $e): string => '#'.$e['order'], $offGrid)),
        );

        foreach ($elements as $e) {
            if ($e['isText'] && $e['sizes'] !== [] && max($e['sizes']) === ($sizes[0] ?? null)) {
                // The largest type is the one a composition trial is almost
                // always about. Its box centre is reported, AND its alignment,
                // because a left-aligned headline in a box that bleeds right
                // has a centred BOX and off-axis TEXT — reporting the centre
                // alone would call it centred.
                $lines[] = sprintf(
                    'largest type (#%d) box centre is at x %.3f, y %.3f (slide centre is 0.500, 0.500); text is %s',
                    $e['order'],
                    $e['x'] + $e['w'] / 2,
                    $e['y'] + $e['h'] / 2,
                    $e['align'] !== '' ? self::alignment($e['align']) : 'inheriting its alignment',
                );

                break;
            }
        }

        return $lines;
    }

    /**
     * @param  list<array<string,mixed>>  $elements
     * @return list<string>
     */
    private static function overlaps(array $elements): array
    {
        $lines = [];

        for ($i = 0; $i < count($elements); $i++) {
            for ($j = $i + 1; $j < count($elements); $j++) {
                $a = $elements[$i];
                $b = $elements[$j];

                // Computed in EMU, never on the rounded fractions — two boxes
                // that touch at 0.4999 and 0.5001 would otherwise be reported
                // as overlapping or not depending on the display precision.
                $ix = min($a['emu']['x'] + $a['emu']['cx'], $b['emu']['x'] + $b['emu']['cx']) - max($a['emu']['x'], $b['emu']['x']);
                $iy = min($a['emu']['y'] + $a['emu']['cy'], $b['emu']['y'] + $b['emu']['cy']) - max($a['emu']['y'], $b['emu']['y']);

                if ($ix <= 0 || $iy <= 0) {
                    continue;
                }

                $smaller = min($a['emu']['cx'] * $a['emu']['cy'], $b['emu']['cx'] * $b['emu']['cy']);
                $share = $smaller === 0 ? 0.0 : ($ix * $iy) / $smaller;

                // Later in document order is in front.
                $line = sprintf(
                    'bounding boxes overlap: #%d %s and #%d %s — %d%% of the smaller box; #%d is IN FRONT%s',
                    $a['order'],
                    self::shortLabel($a),
                    $b['order'],
                    self::shortLabel($b),
                    (int) round($share * 100),
                    $b['order'],
                    ($a['isText'] xor $b['isText']) ? ' (a shape and a text element)' : '',
                );

                // A BOX IS NOT ITS GLYPHS, and this is where that bites.
                //
                // The first live composition trial wrote a headline whose text
                // box was 1.08 slide-widths wide holding eight left-aligned
                // characters, with an accent ellipse wholly inside that box.
                // "100% overlap, ellipse in front" is true of the boxes and very
                // likely false of what a person sees: the letters sit at the
                // LEFT of the box and the ellipse is in its right third.
                //
                // Glyph extent needs font metrics this reader does not have, and
                // estimating it would be inventing a fact. So it reports where
                // the overlap falls ACROSS the text box, plus the alignment, and
                // leaves the visual question to the reviewer with the geometry
                // that makes the risk legible.
                foreach ([$a, $b] as $text) {
                    if (! $text['isText'] || $text['emu']['cx'] === 0) {
                        continue;
                    }

                    $from = (max($a['emu']['x'], $b['emu']['x']) - $text['emu']['x']) / $text['emu']['cx'];
                    $to = (min($a['emu']['x'] + $a['emu']['cx'], $b['emu']['x'] + $b['emu']['cx']) - $text['emu']['x']) / $text['emu']['cx'];

                    $line .= sprintf(
                        '. BOX-TO-BOX ONLY: the overlap spans %d%%–%d%% across the width of #%d\'s text box, and that text is %s — a text box can be far wider than its letters, and how wide the letters are depends on the font the VIEWER renders with, so this does not show the letters are covered',
                        (int) round($from * 100),
                        (int) round($to * 100),
                        $text['order'],
                        $text['align'] !== '' ? self::alignment($text['align']) : 'inheriting its alignment',
                    );
                }

                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** @param array<string,mixed> $e */
    private static function offGrid(array $e): bool
    {
        foreach (['x', 'y'] as $axis) {
            $steps = $e[$axis] / self::GRID;

            // A tolerance of one EMU's worth, so a value the writer rounded
            // from an exact multiple is still on the grid.
            if (abs($steps - round($steps)) > 1e-4) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string,mixed>  $e
     * @return list<string>
     */
    private static function bleeds(array $e): array
    {
        $edges = [];

        if ($e['x'] < 0) {
            $edges[] = 'left';
        }
        if ($e['x'] + $e['w'] > 1) {
            $edges[] = 'right';
        }
        if ($e['y'] < 0) {
            $edges[] = 'top';
        }
        if ($e['y'] + $e['h'] > 1) {
            $edges[] = 'bottom';
        }

        return $edges;
    }

    /** @param array<string,mixed> $e */
    private static function entirelyOffSlide(array $e): bool
    {
        return $e['x'] >= 1 || $e['y'] >= 1 || $e['x'] + $e['w'] <= 0 || $e['y'] + $e['h'] <= 0;
    }

    /** @param array<string,mixed> $e */
    private static function shortLabel(array $e): string
    {
        $what = $e['isText'] ? 'text' : ($e['geometry'] !== '' ? $e['geometry'] : $e['kind']);

        return $e['name'] !== '' ? "{$what} '{$e['name']}'" : $what;
    }

    private static function alignment(string $algn): string
    {
        return match ($algn) {
            'l' => 'left-aligned',
            'ctr' => 'centred',
            'r' => 'right-aligned',
            'just' => 'justified',
            default => "aligned {$algn}",
        };
    }

    private static function pt(float $size): string
    {
        return (floor($size) === $size ? (string) (int) $size : (string) $size).'pt';
    }
}
