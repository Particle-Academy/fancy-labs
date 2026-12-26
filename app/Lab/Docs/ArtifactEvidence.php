<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * What is ACTUALLY in the document, read from the bytes.
 *
 * ## Why the reviewer is given this and not the schema
 *
 * The semantic question — "does this document have flair, or is it a grid of
 * plain text?" — cannot be answered from the schema the agent submitted. A
 * schema that reads rich and a document that renders plain are the same input
 * to any check that stops before the writer.
 *
 * That is not a hypothetical. This estate has shipped, twice, a writer that
 * accepted a rich schema and emitted a plain document: `holy-sheet` discarded an
 * entire table when a styled cell was added beside it, and `dark-slide` ignored
 * the `theme.fonts.mono` it was handed in all three engines. Both accepted
 * perfect input and both reported success.
 *
 * So the reviewer is handed observations taken from the ARTIFACT — fonts that
 * are really in the font table, fills that are really in the style table,
 * number formats that really apply — and never the request that produced it.
 *
 * ## These are observations, not a score
 *
 * Deliberately no single "flair number". A score invites a threshold, a
 * threshold invites tuning it until runs pass, and at that point the lab is
 * measuring its own threshold. The reviewer gets facts and the pre-set
 * expectation, and has to say which of them it thinks was met.
 */
final readonly class ArtifactEvidence
{
    /**
     * @param  list<string>  $observations  plain-language facts about the artifact
     * @param  array<string,int>  $counts  the raw measurements behind them
     */
    public function __construct(
        public string $kind,
        public array $observations,
        public array $counts,
        /**
         * The subset of `$counts` that had to be ASKED for.
         *
         * Every document of a kind carries some structure whatever you do:
         * a deck has at least one shape, a `.docx` always declares a page size
         * and a font table, a workbook always has a style table. Counting those
         * as evidence of care makes "is this plain" impossible to answer no to
         * — which is the same trap as an assertion that cannot fail, and it is
         * the plain control that caught it here.
         *
         * So `isPlain()` reads only the fields a plain document genuinely has
         * none of. The full `$counts` still reaches the reviewer, because
         * "1 slide, 1 shape" is context worth having even when it proves
         * nothing.
         *
         * @var array<string,int>
         */
        public array $discretionary,
        /**
         * The actual VALUES behind identity-bearing facts, not counts of them.
         *
         * A count cannot answer "does it wear the brand it was given". The
         * first live run proved that: the reviewer returned UNKNOWN on a deck
         * and was right to — `brand fonts: 2` and `theme colours: 12` do not
         * tell it whether the fonts are the two the brief named or whether the
         * hexes are the three it asked for.
         *
         * So anything a brief can name specifically — typefaces, colours,
         * number format codes, the text on the page — is reported as the value
         * found rather than as a tally. Counts stay for things that are
         * genuinely quantities.
         *
         * @var array<string,list<string>>
         */
        public array $values = [],
    ) {}

    /**
     * Read one written document.
     *
     * @param  array<string,string>  $parts  the unzipped package
     * @param  array<string, list<list<string>>>  $computed  a workbook's recalculated values (`Rendering::$sheets`), when it has been rendered
     */
    public static function from(string $kind, array $parts, array $computed = []): self
    {
        return match ($kind) {
            DocTools::KIND_WORKBOOK => self::fromWorkbook($parts, $computed),
            DocTools::KIND_DECK => self::fromDeck($parts),
            DocTools::KIND_DOCUMENT => self::fromDocument($parts),
        };
    }

    /**
     * Everything the reviewer is shown: the tallies AND the named values.
     *
     * @return list<string>
     */
    public function forReview(): array
    {
        $lines = $this->observations;

        foreach ($this->values as $label => $found) {
            $lines[] = $found === []
                ? "no {$label}"
                : "{$label}: ".implode(' | ', $found);
        }

        return $lines;
    }

    /** True when the document carries no presentation at all beyond defaults. */
    public function isPlain(): bool
    {
        return array_sum($this->discretionary) === 0;
    }

    /**
     * @param  array<string,string>  $parts
     * @param  array<string, list<list<string>>>  $computed
     */
    private static function fromWorkbook(array $parts, array $computed = []): self
    {
        $styles = $parts['xl/styles.xml'] ?? '';
        $sheet = self::firstMatching($parts, '/^xl\/worksheets\/sheet\d+\.xml$/');

        $counts = [
            // Custom number formats are what turn 1250000.5 into $1,250,000.50.
            'number formats' => substr_count($styles, '<numFmt '),
            // Index 0 is the default fill and index 1 is the reserved gray125
            // pattern that every workbook carries, so neither counts as styling.
            'fills' => max(0, substr_count($styles, '<fill>') - 2),
            'bold runs' => substr_count($styles, '<b/>'),
            'coloured text' => substr_count($styles, '<color rgb='),
            'borders' => max(0, substr_count($styles, '<border>') - 1),
            'merged regions' => substr_count($sheet, '<mergeCell '),
            'frozen panes' => substr_count($sheet, 'state="frozen"'),
            'formulas' => substr_count($sheet, '<f>'),
        ];
        $charts = self::charts($parts, 'xl');
        $counts['charts'] = count($charts);

        // EVERY SHEET'S CELLS, with formula results. This was 12 inline
        // strings from the first sheet: no second sheet, no shared strings, no
        // numbers, no formula results. See WorkbookText. The counts above are
        // still the first sheet's, as they were.
        $observations = [...self::describe($counts), ...WorkbookText::read($parts, $computed)->observations()];

        return new self(DocTools::KIND_WORKBOOK, $observations, $counts, $counts, [
            'number format codes' => self::matches('/<numFmt[^>]*formatCode="([^"]*)"/', $styles),
            ...self::chartValues($charts),
        ]);
    }

    /** @param array<string,string> $parts */
    private static function fromDeck(array $parts): self
    {
        $theme = $parts['ppt/theme/theme1.xml'] ?? '';
        $slides = self::allMatching($parts, '/^ppt\/slides\/slide\d+\.xml$/');
        $notes = self::allMatching($parts, '/^ppt\/notesSlides\/notesSlide\d+\.xml$/');

        // Calibri is what a deck gets when it names no fonts at all, so a theme
        // still carrying it is a theme nobody set.
        $brandFonts = substr_count($theme, '<a:latin typeface="') - substr_count($theme, 'typeface="Calibri"');

        $counts = [
            'slides' => count($slides),
            'brand fonts' => max(0, $brandFonts),
            'theme colours' => substr_count($theme, '<a:srgbClr val='),
            'shapes' => substr_count(implode('', $slides), '<p:sp>'),
            'tables' => substr_count(implode('', $slides), '<a:tbl>'),
            'speaker notes' => count($notes),
        ];
        $charts = self::charts($parts, 'ppt');
        $counts['charts'] = count($charts);

        // Slides, theme colours and shapes are what a deck has for existing at
        // all — one text box is one shape, and the default theme carries a full
        // colour scheme. Only brand fonts, tables and speaker notes had to be
        // asked for.
        $discretionary = $counts;
        unset($discretionary['slides'], $discretionary['theme colours'], $discretionary['shapes']);

        // WHERE things are, not just how many.
        //
        // Without this the reviewer returned UNKNOWN on the first composition
        // trial — "no positional, sizing, or z-order data" — about a deck whose
        // every answer was in the file. Appended to the observations rather than
        // counted into `$discretionary`, so what reads as "plain" is unchanged:
        // this adds what can be judged, not what counts as effort.
        $observations = [...self::describe($counts), ...DeckLayout::read($parts)->observations()];

        // WHICH FONTS ARE ACTUALLY IN THE FILE, as opposed to named by it.
        //
        // A theme saying `typeface="Bebas Neue"` is a request. The font only
        // renders where it is installed, unless the file embeds it
        // (`<p:embeddedFontLst>` plus `ppt/fonts/*`). The first composition
        // trial embedded nothing, and rendered on a machine without its fonts
        // the "condensed display headline" came out in a wide fallback sans —
        // the brand typography the brief was about did not survive, while the
        // evidence reported the three typefaces as though they were what showed.
        //
        // It also decides overlaps. A fallback face is a different WIDTH, so
        // whether an accent visibly covers a headline's letters can differ
        // between the file's intended font and whatever a viewer substitutes.
        // That trial's ellipse covered the letters in the fallback render and
        // would very likely have cleared a real condensed face. The file cannot
        // settle it, and the reviewer has to know that rather than assume.
        //
        // dark-slide 0.10 can embed a host's fonts, so the evidence now says
        // WHICH faces and variants are carried, and names every face the text
        // asks for that is not. A count said "1" whether or not the one embedded
        // font was the one the headline used.
        $observations = [...$observations, ...self::fontEvidence($parts, $theme, $slides)];

        // EVERY SLIDE'S TEXT, in presentation order, with its notes. This was
        // the first 15 slide runs and the first 5 note runs, in part order.
        // See DeckText.
        $observations = [...$observations, ...DeckText::read($parts)->observations()];

        return new self(DocTools::KIND_DECK, $observations, $counts, $discretionary, [
            'typefaces in the theme' => array_values(array_unique(self::matches('/<a:latin typeface="([^"]*)"/', $theme))),
            'theme colours' => array_values(array_unique(self::matches('/<a:srgbClr val="([0-9A-Fa-f]{6})"/', $theme))),
            ...self::chartValues($charts),
        ]);
    }

    /**
     * What the file embeds, and which requested faces it does not.
     *
     * A face is "requested" when the theme names it as the heading or body font,
     * or a text run names it with `<a:latin typeface>`. `+mj-lt` / `+mn-lt` are
     * references to those theme fonts, not faces, and are left out.
     *
     * @param  array<string,string>  $parts
     * @param  list<string>  $slides
     * @return list<string>
     */
    private static function fontEvidence(array $parts, string $theme, array $slides): array
    {
        $embedded = [];
        preg_match_all('/<p:embeddedFont>(.*?)<\/p:embeddedFont>/s', $parts['ppt/presentation.xml'] ?? '', $entries);
        foreach ($entries[1] as $entry) {
            if (preg_match('/<p:font\b[^>]*\btypeface="([^"]*)"/', $entry, $face)) {
                preg_match_all('/<p:(regular|bold|italic|boldItalic)\b/', $entry, $variants);
                $embedded[html_entity_decode($face[1], ENT_QUOTES | ENT_XML1)] = $variants[1];
            }
        }

        $requested = [];
        foreach ([...self::matches('/<a:(?:majorFont|minorFont)>\s*<a:latin typeface="([^"]*)"/', $theme), ...self::matches('/<a:latin typeface="([^"]*)"/', implode('', $slides))] as $face) {
            $face = html_entity_decode($face, ENT_QUOTES | ENT_XML1);
            if ($face !== '' && ! str_starts_with($face, '+')) {
                $requested[$face] = true;
            }
        }

        if ($embedded === []) {
            return ['fonts embedded in the file: NONE — every typeface named here renders only where it is installed; anywhere else a fallback face is substituted, which changes text width and can change what visibly overlaps'];
        }

        $listed = [];
        foreach ($embedded as $face => $variants) {
            $listed[] = $face.' ('.($variants === [] ? 'no variants' : implode(', ', $variants)).')';
        }
        $lines = ['fonts embedded in the file: '.implode('; ', $listed)];

        $missing = array_values(array_diff(array_keys($requested), array_keys($embedded)));
        $lines[] = $missing === []
            ? 'every typeface the deck asks for is embedded'
            : 'typefaces the deck asks for that are NOT embedded, so render only where installed: '.implode(', ', $missing);

        return $lines;
    }

    /** @param array<string,string> $parts */
    private static function fromDocument(array $parts): self
    {
        $body = $parts['word/document.xml'] ?? '';
        $styles = $parts['word/styles.xml'] ?? '';

        $counts = [
            // A styled heading is what gives a document an outline: a navigation
            // pane, an automatic contents page, and something a screen reader
            // can jump between. A large bold paragraph looks identical and has
            // none of it.
            'styled headings' => substr_count($body, '<w:pStyle w:val="Heading'),
            'tables' => substr_count($body, '<w:tbl>'),
            'repeating table headers' => substr_count($body, '<w:tblHeader/>'),
            'numbered or bulleted lists' => substr_count($body, '<w:numPr>'),
            'bold runs' => substr_count($body, '<w:b/>'),
            'coloured text' => substr_count($body, '<w:color '),
            'shaded text' => substr_count($body, '<w:shd '),
            'page setup' => substr_count($body, '<w:pgSz '),
        ];

        $counts['document fonts'] = substr_count($styles, '<w:rFonts ');
        $charts = self::charts($parts, 'word');
        $counts['charts'] = count($charts);

        // `<w:pgSz>` and the style table's `<w:rFonts>` are in every `.docx`
        // ever written, including one with four bare paragraphs in it.
        $discretionary = $counts;
        unset($discretionary['page setup'], $discretionary['document fonts']);

        // THE WHOLE TEXT, not a sample of it. This was the first 15 `<w:t>`
        // runs at 120 characters each, which ends inside the opening paragraph
        // of any real document: runs 706, 708 and 712 were judged UNKNOWN or
        // FAIL for a fee table, an expense cap and a closing callout that were
        // all in the file. DocumentText documents the limit and says when it
        // was reached. Appended to the observations, not `$discretionary`, so
        // what reads as "plain" is unchanged.
        $observations = [...self::describe($counts), ...DocumentText::read($parts)->observations()];

        return new self(DocTools::KIND_DOCUMENT, $observations, $counts, $discretionary, [
            'heading styles used' => array_values(array_unique(self::matches('/<w:pStyle w:val="(Heading\d)"/', $body))),
            'fonts declared' => array_values(array_unique(self::matches('/w:ascii="([^"]*)"/', $styles))),
            ...self::chartValues($charts),
        ]);
    }

    /**
     * Every chart the package carries, as `type "title"`.
     *
     * The evidence had no line for charts in any kind, so a chart the agent DID
     * make was invisible to the reviewer: run #117's workbook drew its MRR trend
     * as a line chart, holy-sheet wrote it and reads it back, and the semantic
     * review failed the lane for "no chart object". Read from the chart parts
     * themselves (`xl/charts`, `ppt/charts`, `word/charts`), so it is what the
     * file carries and not what was asked for.
     *
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private static function charts(array $parts, string $root): array
    {
        $out = [];

        foreach (self::allMatching($parts, '/^'.$root.'\/charts\/chart\d+\.xml$/') as $xml) {
            // The plot element names the type: c:lineChart, c:barChart, c:pieChart, ...
            $type = preg_match('/<c:(\w+?)Chart\b/', $xml, $m) ? $m[1] : 'chart';
            if ($type === 'bar' && preg_match('/<c:barDir val="col"/', $xml)) {
                $type = 'column';
            }
            $title = '';
            if (preg_match('/<c:title>(.*?)<\/c:title>/s', $xml, $t)) {
                $title = implode('', self::matches('/<a:t(?:\s[^>]*)?>([^<]*)<\/a:t>/', $t[1]));
            }
            $out[] = $title === '' ? "{$type} (untitled)" : "{$type} \"{$title}\"";
        }

        return $out;
    }

    /**
     * @param  list<string>  $charts
     * @return array<string,list<string>>
     */
    private static function chartValues(array $charts): array
    {
        return $charts === [] ? [] : ['chart types and titles' => $charts];
    }

    /**
     * @param  array<string,int>  $counts
     * @return list<string>
     */
    private static function describe(array $counts): array
    {
        $out = [];

        foreach ($counts as $label => $n) {
            $out[] = $n === 0
                // Stated rather than omitted. "No merged regions" is a fact the
                // reviewer needs; an absent line reads as "not measured", and
                // the two send a reader to different places.
                ? "no {$label}"
                : "{$label}: {$n}";
        }

        return $out;
    }

    /**
     * Every capture of a pattern, in document order.
     *
     * @return list<string>
     */
    private static function matches(string $pattern, string $subject): array
    {
        preg_match_all($pattern, $subject, $found);

        // Captured whole, then TRUNCATED for display.
        //
        // These patterns used to cap the capture itself with a bounded
        // quantifier, which does not shorten a long value — it fails to match
        // it at all, and the value then reads as absent. A 135-character
        // speaker note reading "Open on the revenue number, not the agenda..."
        // was reported as "no speaker note text", and the reviewer correctly
        // failed the deck on evidence that was false.
        //
        // An evidence reader claiming absence when it means "I did not look
        // properly" is the worst thing it can do: every verdict downstream is
        // then confidently wrong. Length must never decide whether something is
        // seen.
        return array_values(array_map(
            static function (string $value): string {
                // DECODED, because these come straight out of XML. A number
                // format is stored as `&quot;$&quot;#,##0.00` and rendering that
                // verbatim puts entity noise in front of a reviewer and a
                // reader — the model then has to guess whether `&quot;` is part
                // of the format. It is not; it is a quote.
                $value = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');

                return mb_strlen($value) > 120 ? mb_substr($value, 0, 117).'...' : $value;
            },
            array_map('strval', $found[1] ?? []),
        ));
    }

    /** @param array<string,string> $parts */
    private static function firstMatching(array $parts, string $pattern): string
    {
        foreach ($parts as $name => $content) {
            if (preg_match($pattern, $name) === 1) {
                return $content;
            }
        }

        return '';
    }

    /**
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private static function allMatching(array $parts, string $pattern): array
    {
        $out = [];

        foreach ($parts as $name => $content) {
            if (preg_match($pattern, $name) === 1) {
                $out[] = $content;
            }
        }

        return $out;
    }
}
