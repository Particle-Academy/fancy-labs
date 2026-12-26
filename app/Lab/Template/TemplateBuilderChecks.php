<?php

declare(strict_types=1);

namespace App\Lab\Template;

/**
 * Judges a `template-builder-v1` run (lanes/template-builder/driver.mjs): a
 * person builds a quote template in @particle-academy/fancy-template-ui from
 * nothing, and the result must be what fancy-template and fine-print need.
 *
 * The expectations are worked out from the scenario the driver plays (and the
 * app's fixed data: three line items), NOT captured from a run:
 *
 *   - the host's "Quote totals" kind is required once: present from the start,
 *     its remove button disabled, never offered again;
 *   - the letterhead is "Acme Engines Ltd" | "Quote {{ quote.number }}", the
 *     footer "Page {page} of {pages}" (page-number chips, not fields);
 *   - text a person types with braces stays literal (escaped), field chips
 *     become whole tokens;
 *   - the line items repeat through a `$spread` over `lines` as `item`, its
 *     first element the guarded page break `{"$if": "!$first", "type": "pageBreak"}`,
 *     so three items give three pages;
 *   - the exact preview's pages ARE a direct render's pages, hash for hash.
 */
final class TemplateBuilderChecks
{
    public const STEPS = [
        'candidate-loaded',
        'required-once',
        'letterhead',
        'fields-as-chips',
        'literal-braces',
        'repeat-spread',
        'variables',
        'keyboard-reorder',
        'inspect-clean',
        'page-count',
        'page-for-page',
        'staged-edits',
        'reopen-identical',
        'console-clean',
    ];

    /** The app's fixed preview data has three line items, and each starts a page but the first. */
    public const PAGES = 3;

    public const HEADER = ['left' => 'Acme Engines Ltd', 'right' => 'Quote {{ quote.number }}'];

    public const FOOTER = ['center' => 'Page {page} of {pages}'];

    public const GUARDED_BREAK = ['$if' => '!$first', 'type' => 'pageBreak'];

    private const WHY = [
        'candidate-loaded' => 'the browser must have run the fancy-template-ui candidate, or the run measured nothing about it',
        'required-once' => 'a host kind marked required once is present from the start, cannot be removed and is not offered twice',
        'letterhead' => 'the header and footer bands hold the typed text, a field chip and page-number chips, as one-line slots',
        'fields-as-chips' => 'a field inserted from the host list becomes a whole token in run text',
        'literal-braces' => 'braces a person types stay text: they are escaped, never a token',
        'repeat-spread' => 'a repeating section with a page each is a $spread over the list, with a guarded page break first and the item fields inside',
        'variables' => 'the template declares exactly the fields it reads, with the list\'s item fields',
        'keyboard-reorder' => 'a block moves with the keyboard alone (Space, End, Space)',
        'inspect-clean' => 'the saved template inspects clean at save time',
        'page-count' => 'three line items, a page each: three pages, in the preview and in a direct render',
        'page-for-page' => 'the exact preview\'s page images are a direct render\'s, hash for hash',
        'staged-edits' => 'a staged agent edit changes nothing until a person accepts it, and a rejected one never applies',
        'reopen-identical' => 'reopening the saved template emits no change and compiles to the identical document',
        'console-clean' => 'the builder logs no console error and throws nothing',
    ];

    /**
     * @param  array<string,mixed>  $run
     * @return array{steps: list<array{call:string, pass:bool, problems:list<string>, why:string}>, failures: list<array{check:string, step:?string, detail:string}>}
     */
    public static function evaluate(array $run): array
    {
        $steps = [];
        $failures = [];
        foreach ((array) ($run['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }
        foreach (self::STEPS as $call) {
            $problems = self::problems($call, $run);
            $steps[] = ['call' => $call, 'pass' => $problems === [], 'problems' => $problems, 'why' => self::WHY[$call]];
            foreach ($problems as $p) {
                $failures[] = ['check' => $call, 'step' => $call, 'detail' => $p];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @param array<string,mixed> $run
     * @return array<string,mixed>|null */
    private static function step(array $run, string $name): ?array
    {
        foreach ((array) ($run['steps'] ?? []) as $s) {
            if (is_array($s) && ($s['name'] ?? null) === $name) {
                return $s;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $run
     * @return list<string> */
    private static function problems(string $call, array $run): array
    {
        $need = static function (string $name) use ($run): array {
            $s = self::step($run, $name);
            if ($s === null) {
                throw new MissingStep("the driver never observed step {$name}");
            }
            if (($s['ok'] ?? false) !== true) {
                throw new MissingStep("step {$name} failed in the browser: ".(string) ($s['error'] ?? 'no reason'));
            }

            return $s;
        };
        $template = is_array($run['observations']['template'] ?? null) ? $run['observations']['template'] : [];
        $doc = is_array($template['document'] ?? null) ? $template['document'] : [];
        $blocks = is_array($doc['blocks'] ?? null) ? $doc['blocks'] : [];

        try {
            return match ($call) {
                'candidate-loaded' => in_array('@particle-academy/fancy-template-ui', (array) ($run['coverage']['packages'] ?? []), true)
                    ? [] : ['the browser coverage does not include @particle-academy/fancy-template-ui'],
                'required-once' => self::requiredOnce($need('opens'), $blocks),
                'letterhead' => self::letterhead($doc),
                'fields-as-chips' => self::fieldsAsChips($blocks),
                'literal-braces' => self::literalBraces($blocks),
                'repeat-spread' => self::repeatSpread($blocks),
                'variables' => self::variables($template),
                'keyboard-reorder' => self::keyboard($need('keyboard-move'), $blocks),
                'inspect-clean' => (($need('verify')['inspect'] ?? null) === ['ok' => true, 'issues' => []])
                    ? [] : ['inspect answered '.json_encode($need('verify')['inspect'] ?? null)],
                'page-count' => self::pageCount($need('verify'), $need('exact-preview')),
                'page-for-page' => self::pageForPage($need('verify')),
                'staged-edits' => self::staged($need('pending')),
                'reopen-identical' => self::reopen($need('reopen')),
                'console-clean' => array_map(static fn ($m): string => 'console: '.(string) $m, array_slice((array) ($run['console'] ?? []), 0, 5)),
            };
        } catch (MissingStep $e) {
            return [$e->getMessage()];
        }
    }

    /** @return list<string> */
    private static function requiredOnce(array $opens, array $blocks): array
    {
        $p = [];
        if (($opens['blocks'] ?? null) !== ['host:acme:totals']) {
            $p[] = 'the builder did not open with exactly the totals block: '.json_encode($opens['blocks'] ?? null);
        }
        if (($opens['removeDisabled'] ?? null) !== true) {
            $p[] = 'the totals block\'s remove button was not disabled';
        }
        if (($opens['offeredAgain'] ?? null) !== false) {
            $p[] = 'the add menu offered the totals block a second time';
        }
        $totals = array_filter($blocks, static fn ($b): bool => is_array($b) && str_contains((string) json_encode($b), 'Total: '));
        if (count($totals) !== 1) {
            $p[] = 'the saved document holds '.count($totals).' totals blocks, not one';
        }

        return $p;
    }

    /** @return list<string> */
    private static function letterhead(array $doc): array
    {
        $p = [];
        $page = is_array($doc['page'] ?? null) ? $doc['page'] : [];
        if (($page['header'] ?? null) !== self::HEADER) {
            $p[] = 'header is '.json_encode($page['header'] ?? null).', expected '.json_encode(self::HEADER);
        }
        if (($page['footer'] ?? null) !== self::FOOTER) {
            $p[] = 'footer is '.json_encode($page['footer'] ?? null).', expected '.json_encode(self::FOOTER);
        }
        if (($page['size'] ?? null) !== 'a4') {
            $p[] = 'paper is '.json_encode($page['size'] ?? null).', expected a4';
        }

        return $p;
    }

    /** @return list<string> */
    private static function runTexts(mixed $block): array
    {
        $out = [];
        foreach ((array) (is_array($block) ? ($block['runs'] ?? []) : []) as $r) {
            if (is_array($r) && is_string($r['text'] ?? null)) {
                $out[] = $r['text'];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function fieldsAsChips(array $blocks): array
    {
        $p = [];
        $heading = $blocks[0] ?? null;
        if (! is_array($heading) || ($heading['type'] ?? null) !== 'heading' || self::runTexts($heading) !== ['Quote ', '{{ quote.number }}']) {
            $p[] = 'the first block is not the heading "Quote " + {{ quote.number }}: '.json_encode(self::runTexts($heading));
        }
        $text = $blocks[1] ?? null;
        $texts = self::runTexts($text);
        if (($texts[0] ?? null) !== 'Dear ' || ($texts[1] ?? null) !== '{{ customer.name }}') {
            $p[] = 'the second block does not start "Dear " + {{ customer.name }}: '.json_encode($texts);
        }

        return $p;
    }

    /** @return list<string> */
    private static function literalBraces(array $blocks): array
    {
        $texts = self::runTexts($blocks[1] ?? null);
        $last = (string) end($texts);
        $expected = ', here is the quote you asked for. {{ "{{" }} not a field }}';

        return $last === $expected ? [] : ['typed braces were written as '.json_encode($last).', expected the escaped '.json_encode($expected)];
    }

    /** @return list<string> */
    private static function repeatSpread(array $blocks): array
    {
        $spreads = array_values(array_filter($blocks, static fn ($b): bool => is_array($b) && ($b['$spread'] ?? null) === true));
        if (count($spreads) !== 1) {
            return ['the document holds '.count($spreads).' $spread blocks, not one'];
        }
        $s = $spreads[0];
        $p = [];
        if (($s['$each'] ?? null) !== 'lines' || ($s['$as'] ?? null) !== 'item') {
            $p[] = 'the spread is over '.json_encode($s['$each'] ?? null).' as '.json_encode($s['$as'] ?? null).', expected lines as item';
        }
        $value = is_array($s['$value'] ?? null) ? $s['$value'] : [];
        if (($value[0] ?? null) !== self::GUARDED_BREAK) {
            $p[] = 'the group does not start with the guarded page break: '.json_encode($value[0] ?? null);
        }
        if (self::runTexts($value[1] ?? null) !== ['{{ item.title }}']) {
            $p[] = 'the item heading is '.json_encode(self::runTexts($value[1] ?? null)).', expected exactly {{ item.title }}';
        }
        if (self::runTexts($value[2] ?? null) !== ['{{ item.body }}', ' Amount: ', '{{ item.amount }}']) {
            $p[] = 'the item text is '.json_encode(self::runTexts($value[2] ?? null));
        }
        if (count($value) !== 3) {
            $p[] = 'the group holds '.count($value).' elements, expected the break, a heading and a text';
        }

        return $p;
    }

    /** @return list<string> */
    private static function variables(array $template): array
    {
        $v = is_array($template['variables'] ?? null) ? $template['variables'] : [];
        $p = [];
        $keys = array_keys($v);
        sort($keys);
        if ($keys !== ['customer', 'lines', 'quote']) {
            $p[] = 'declares '.json_encode($keys).', expected customer, lines, quote';
        }
        $quote = array_keys((array) ($v['quote']['properties'] ?? []));
        sort($quote);
        if ($quote !== ['number', 'total']) {
            $p[] = 'quote declares '.json_encode($quote).', expected number and total (read by the band, the heading and the totals kind)';
        }
        $items = array_keys((array) ($v['lines']['items']['properties'] ?? []));
        sort($items);
        if ($items !== ['amount', 'body', 'title'] || ($v['lines']['type'] ?? null) !== 'array') {
            $p[] = 'lines is not an array of {title, body, amount}: '.json_encode($v['lines'] ?? null);
        }

        return $p;
    }

    /** @return list<string> */
    private static function keyboard(array $move, array $blocks): array
    {
        $p = [];
        $before = (array) ($move['before'] ?? []);
        $after = (array) ($move['after'] ?? []);
        if (($before[0] ?? null) !== 'host:acme:totals') {
            $p[] = 'the totals block was not first before the move: '.json_encode($before);
        }
        if (end($after) !== 'host:acme:totals' || count($after) !== count($before)) {
            $p[] = 'after Space, End, Space the order is '.json_encode($after).', expected the totals block last';
        }
        $lastBlock = end($blocks);
        if (! is_array($lastBlock) || ! str_contains((string) json_encode($lastBlock), 'Total: ')) {
            $p[] = 'the saved document does not end with the totals block';
        }

        return $p;
    }

    /** @return list<string> */
    private static function pageCount(array $verify, array $preview): array
    {
        $p = [];
        if (($preview['mode'] ?? null) !== 'exact') {
            $p[] = 'the preview was in '.json_encode($preview['mode'] ?? null).' mode, not exact (the default when the host renders pages)';
        }
        if (($verify['error'] ?? null) !== null) {
            $p[] = 'a direct render of the saved template failed: '.json_encode($verify['error']);
        }
        if (($verify['count'] ?? null) !== self::PAGES) {
            $p[] = 'a direct render has '.json_encode($verify['count'] ?? null).' pages, expected '.self::PAGES;
        }
        if (($verify['previewCount'] ?? null) !== self::PAGES) {
            $p[] = 'the exact preview showed '.json_encode($verify['previewCount'] ?? null).' pages, expected '.self::PAGES;
        }

        return $p;
    }

    /** @return list<string> */
    private static function pageForPage(array $verify): array
    {
        $direct = array_values((array) ($verify['pages'] ?? []));
        $shown = array_values((array) ($verify['previewPages'] ?? []));
        if ($direct === []) {
            return ['no page hashes from the direct render'];
        }
        if ($direct !== $shown) {
            $diff = [];
            foreach ($direct as $i => $h) {
                if (($shown[$i] ?? null) !== $h) {
                    $diff[] = $i + 1;
                }
            }

            return ['the preview differs from a direct render on page(s) '.implode(', ', $diff ?: ['count']).' ('.count($shown).' shown, '.count($direct).' rendered)'];
        }

        return [];
    }

    /** @return list<string> */
    private static function staged(array $pending): array
    {
        $p = [];
        $before = (array) ($pending['before'] ?? []);
        $while = (array) ($pending['whileStaged'] ?? []);
        $reject = (array) ($pending['afterReject'] ?? []);
        $accept = (array) ($pending['afterAccept'] ?? []);
        if (($while['changes'] ?? null) !== ($before['changes'] ?? -1) || ($while['accent'] ?? null) !== ($before['accent'] ?? null)) {
            $p[] = 'the template changed while the proposals were only staged';
        }
        if (($reject['changes'] ?? null) !== ($before['changes'] ?? -1) || ($reject['hasBreakNode'] ?? true) !== false) {
            $p[] = 'rejecting a proposal changed the template';
        }
        if (($accept['accent'] ?? null) !== '#AA3300' || ($accept['changes'] ?? null) !== ($before['changes'] ?? -2) + 1) {
            $p[] = 'accepting the accent proposal did not apply it exactly once: '.json_encode($accept);
        }
        if (($accept['hasBreakNode'] ?? true) !== false) {
            $p[] = 'the rejected page break was applied after all';
        }

        return $p;
    }

    /** @return list<string> */
    private static function reopen(array $reopen): array
    {
        $p = [];
        if (($reopen['changes'] ?? null) !== 0) {
            $p[] = 'reopening emitted '.json_encode($reopen['changes'] ?? null).' change(s); opening must change nothing';
        }
        if (($reopen['drift'] ?? null) !== false) {
            $p[] = 'reopening reported drift between editor and document';
        }
        if (($reopen['identical'] ?? null) !== true) {
            $p[] = 'the reopened template does not compile to the identical document';
        }

        return $p;
    }
}
