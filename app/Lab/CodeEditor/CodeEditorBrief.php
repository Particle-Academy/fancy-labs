<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

final class CodeEditorBrief
{
    public static function get(): array
    {
        return ['slug' => CodeEditorRunner::REFERENCE, 'title' => 'Editor: real key undo, visible caret and a megabyte of plain text',
            'brief' => 'Use the selected site-project fancy-code packed candidate in an isolated real React consumer. In hosted headless Chromium and WebKit, press Enter, Tab and Shift+Tab, including multiline selections. Undo must restore text and selection and redo must restore the edit. At a long file end, Enter and Tab must leave the cursor line visible with word wrap off and on. Open exactly 1 MiB of plain text, press Enter, undo and compare every byte and the cursor; record open/edit/undo times without a timing verdict. WebKit redo is Control+Shift+Z. The receipt must explicitly report Firefox as not tested. Missing browsers, observations, wrong package bytes or browser errors fail. Zero model calls.',
            'structural' => 'Independent authored text/selection expectations, measured caret rectangles, exact megabyte hashes and original finite browser receipts in both engines. Verified packed, installed and bundled candidate bytes are required before coverage.',
            'semantic' => ''];
    }
}

