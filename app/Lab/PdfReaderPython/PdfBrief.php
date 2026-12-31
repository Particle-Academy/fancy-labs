<?php

declare(strict_types=1);

namespace App\Lab\PdfReaderPython;

final class PdfBrief
{
    public static function get(): array
    {
        return ['slug' => PdfRunner::REFERENCE, 'title' => 'Python PDF uploads: guarded reading, word boxes and explicit sources',
            'brief' => 'A finite Python upload processor reads runtime PHP-authored PDFs through the installed fine-print-py candidate with source="bytes". Compare its page text, word boxes and redaction notice with independent PHP reads of the same bytes. Password-required encrypted and damaged PDFs refuse. Literal filenames, authorized local paths, missing files and scheme addresses exercise all three documented reader APIs. No browser, framework, model or external document is used. Only measured execution from the exact selected candidate earns credit.',
            'structural' => <<<'TEXT'
- host: all runtime input hashes, complete original receipts, no network access, clean process exit.
- page-text: the two expected pages retain their exact text and match PHP.
- word-boxes: the expected words, finite non-empty boxes and PHP coordinates agree within 0.000001 points.
- redaction: hidden text is present in the original but absent from guarded text and words; marker, notice and redaction summary match PHP.
- encrypted: a real password-required PDF is refused as encrypted, with PHP's documented message.
- damaged: an irreparably damaged PDF is refused as corrupt, with PHP's documented message.
- bytes-mode: an existing file's name remains literal contents in read, read_unredacted and page_count, without opening it.
- path-mode: the app-authorized local file is actually opened and returns its two pages through every reader API.
- missing-path: a missing authorized filename raises the documented source error through every API and is not parsed as contents.
- schemes: https and file addresses are never opened in bytes, path or legacy mode; no network call is attempted.
TEXT,
            'semantic' => ''];
    }
}
