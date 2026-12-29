<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

final class CodeEditorBrief
{
    public static function get(): array
    {
        $brief = self::gutter();
        $brief['brief'] .= ' In Chromium, also render 20,000 JavaScript lines with highlight bands at the start, around the middle and at the end. At root CSS zoom 1, 0.9 and 1.1, scroll to the start, middle and end. Actual syntax-coloured text and each visible authored highlight band must align within 2 CSS px of its own native textarea row.';
        $brief['structural'] .= ' For the JavaScript case, measure actual coloured text DOM ranges and visible highlight rectangles against independently derived native rows. Every complete visible row must contain the exact authored text in at least two visible syntax colours. Compare the text range centre and both visible highlight edges to the native row, never another editor layer. Missing, transparent or uncoloured layers fail. Offscreen initial estimates are observations, not verdicts.';

        return $brief;
    }

    public static function gutter(): array
    {
        $brief = self::legacy();
        $brief['brief'] .= ' Also open 200,000 plain-text lines at a fractional 669.5 px panel height. At lines 1, 50,000, 99,900, 150,000 and the end, every visible row must have its correct gutter number within 2 CSS px of the native textarea row. Check Chromium and WebKit at 100%, plus Chromium at root CSS zoom 0.9 and 1.1. Zoomed WebKit checks use 20,000 lines at the equivalent five positions; its native textarea becomes uneven beyond that, which is explicitly not tested rather than passed.';
        $brief['structural'] .= ' Derive row height from textarea scrollHeight at height 0, minus its measured vertical padding, divided by the authored line count; never use computed line-height. Independently derive every visible row from the textarea and clipping rectangles, verify labels, coverage and alignment at every required position and zoom, and report the WebKit limit.';

        $brief['semantic'] = 'Use only the measured browser observations, with no model judgement. Timing and memory observations have no performance verdict; the larger zoomed WebKit case is not tested.';

        return $brief;
    }

    public static function legacy(): array
    {
        return ['slug' => CodeEditorRunner::REFERENCE, 'title' => 'Editor: real key undo, visible caret and a megabyte of plain text',
            'brief' => 'Use the selected site-project fancy-code packed candidate in an isolated real React consumer. In hosted headless Chromium and WebKit, press Enter, Tab and Shift+Tab, including multiline selections. Undo must restore text and selection and redo must restore the edit. At a long file end, Enter and Tab must leave the cursor line visible with word wrap off and on. Open exactly 1 MiB of plain text, press Enter, undo and compare every byte and the cursor; record open/edit/undo times without a timing verdict. WebKit redo is Control+Shift+Z. The receipt must explicitly report Firefox as not tested. Missing browsers, observations, wrong package bytes or browser errors fail. Zero model calls.',
            'structural' => 'Independent authored text/selection expectations, measured caret rectangles, exact megabyte hashes and original finite browser receipts in both engines. Verified packed, installed and bundled candidate bytes are required before coverage.',
            'semantic' => ''];
    }
}
