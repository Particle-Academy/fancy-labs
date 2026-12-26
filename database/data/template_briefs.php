<?php

declare(strict_types=1);

/*
| The `template` benchmark (App\Lab\Template): a quote with a page per pricing
| model, rendered through the candidate fancy-template and written by
| fine-print. The structural text is what App\Lab\Template\TemplateChecks
| checks, step by step; keep the two in step.
*/

$structural = <<<'TXT'
A quote template is rendered through the candidate fancy-template, installed into a bare Composer project as a consumer installs it, and written by the fine-print candidate when installed, otherwise its released version, and every step is judged from what the packages answered beside what the use case says must happen.
- The template inspects clean at save time: a `$spread` per pricing model and a builder's `editor` key are both accepted.
- The `editor` key has its own size bound: over `editorBytes` it is TEMPLATE_EDITOR_TOO_LARGE at /editor.
- The `$spread` per model splices each model's group flat into the document's blocks: the title, then per model a page break (not before the first, `$if: "!$first"`), a heading, a lines table and a subtotal, then the total. This holds with and without the `editor` key.
- One heading per model, in the data's order.
- One lines table per model whose rows come from a nested `$each`, every amount written by the money filter from integer minor units: $500.00, $1,200.00, $1,800.00, -$50.00, $12,345.67.
- One subtotal per model ($1,700.00, $1,750.00, $12,345.67), then "Total: $15,795.67".
- The `editor` key is never read, never output and never changed, and the template still renders.
- A plain `$each` table with no `$spread` and no `editor`, which every release renders, renders (the control).
- fine-print validates the rendered quote and lints it with no error.
- Written to PDF and read back, the quote is three pages, one model per page, every amount on the page as the money filter wrote it.
- The run records the fancy-template version and commit it loaded.
TXT;

$semantic = 'A scripted quote render: no semantic verdict applies. The structural checks are the whole judgement.';

$builderStructural = <<<'TXT'
A person builds a quote template from nothing in the candidate @particle-academy/fancy-template-ui, in a headless browser, only through the builder's data-ftb-* handles; the template it saves is rendered by the candidate fancy-template and written by the fine-print candidate when installed, otherwise its released version, and every step is judged from what the packages answered beside what the use case says must happen.
- The builder opens with the host's "Quote totals" block, required exactly once: its remove button is disabled and the add menu never offers it again.
- Page settings: A4, a header band "Acme Engines Ltd" | "Quote {{ quote.number }}" (typed text and a field chip) and a footer "Page {page} of {pages}" built from page-number chips.
- A heading "Quote " + the quote-number chip, and text "Dear " + the customer-name chip, with braces the person typed kept literal (escaped), never a token.
- A repeating section over the line items, a page each: one $spread over `lines` as `item`, its first element the guarded page break {"$if": "!$first", "type": "pageBreak"}, then a heading of exactly the item-title chip and a text of the item's description and amount.
- The template declares exactly the fields it reads: customer.name, quote.number, quote.total and lines[] of {title, body, amount}.
- The totals block moves to the end with the keyboard alone (Space, End, Space).
- The saved template inspects clean.
- Three line items with a page each: three pages, in the exact preview and in a direct render.
- The exact preview's page images are a direct render's, hash for hash (fine-print's own renderer).
- Staged agent edits change nothing until a person presses Accept; a rejected one never applies.
- Reopened in a fresh builder, the saved template emits no change and compiles to the identical document.
- The builder logs no console error, and the run records the fancy-template-ui and fancy-template commits it loaded.
TXT;

return [
    [
        'slug' => 'template-quote-v1',
        'title' => 'fancy-template: a quote with a page per pricing model, written by fine-print',
        'brief' => 'A consumer builds quotes from a fancy-template document template: per pricing model a page break (not before the first), a heading, a lines table and a subtotal, repeated with a $spread, plus a visual builder\'s editor key carried in the template. Render it through fancy-template and write it with fine-print. Check it inspects clean, renders one page per model in the data\'s order with every amount formatted as money, leaves the editor key untouched and out of the output, bounds the editor key on its own, and that fine-print validates it and writes three pages.',
        'structural' => $structural,
        'semantic' => $semantic,
        'reference' => 'template-v1',
    ],
    [
        'slug' => 'template-builder-v1',
        'title' => 'fancy-template-ui: build a quote template from nothing and check its preview page for page',
        'brief' => 'A person builds a quote template in the document builder, @particle-academy/fancy-template-ui: a letterhead with a field and page numbers, a heading and text with field chips, a picture, a line-items section repeated with a page each, and the host\'s required totals block moved to the end with the keyboard. Check the saved template is what fancy-template and fine-print need (inspects clean, a guarded $spread, exactly the fields used), that the exact preview is a direct render page for page, that staged agent edits wait for a person, and that reopening it changes nothing.',
        'structural' => $builderStructural,
        'semantic' => 'A scripted browser build: no semantic verdict applies. The structural checks are the whole judgement.',
        'reference' => 'template-builder-v1',
    ],
];
