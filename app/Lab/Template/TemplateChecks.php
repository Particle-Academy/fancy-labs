<?php

declare(strict_types=1);

namespace App\Lab\Template;

/**
 * Judges a `template` quote result (lanes/template/quote.php) against what the
 * use case says must happen.
 *
 * The expectations are worked out from the quote itself
 * (lanes/template/quote.json), NOT captured from a run of any version: a check
 * whose answer came from the code under test would pass whatever that code did.
 * The quote, in minor units of USD:
 *
 *   Starter  Seats 5 = 50000;  Onboarding 1 = 120000          subtotal 170000
 *   Growth   Seats 20 = 180000; Annual discount 1 = -5000      subtotal 175000
 *   Scale    Seats 100 = 1234567                              subtotal 1234567
 *   total 1579567
 *
 * so the money filter must write $500.00, $1,200.00, $1,800.00, -$50.00 and
 * $12,345.67, and the quote ends "Total: $15,795.67". A `$spread` per model with
 * `$if: "!$first"` on its page break puts one model on each of three pages.
 *
 * The real 0.4.0 run fails every check but the control and the version;
 * tests/Feature/TemplateBenchmarkTest pins that set.
 */
final class TemplateChecks
{
    public const STEPS = [
        'candidate-loaded',
        'inspect-clean',
        'editor-bounded',
        'spread-alone',
        'block-order',
        'headings',
        'tables',
        'paragraphs',
        'editor-untouched',
        'control-each',
        'fine-print-accepts',
        'page-count',
        'page-per-model',
        'money-on-the-page',
    ];

    public const MODELS = ['Starter', 'Growth', 'Scale'];

    /** One model's group: no break before the first, then heading, lines table, subtotal. */
    private const GROUP = ['heading', 'table', 'paragraph'];

    public const MONEY = ['$500.00', '$1,200.00', '$1,800.00', '-$50.00', '$12,345.67', '$1,700.00', '$1,750.00', '$15,795.67'];

    /** Steps whose observation is compared with EXPECTED exactly. */
    public const EXPECTED = [
        'inspect-clean' => ['ok' => true, 'issues' => []],
        'editor-bounded' => ['issues' => ['TEMPLATE_EDITOR_TOO_LARGE /editor']],
        'headings' => ['Quote for Acme Corp', 'Starter', 'Growth', 'Scale'],
        'tables' => [
            [['Item', 'Qty', 'Amount'], ['Seats', '5', '$500.00'], ['Onboarding', '1', '$1,200.00']],
            [['Item', 'Qty', 'Amount'], ['Seats', '20', '$1,800.00'], ['Annual discount', '1', '-$50.00']],
            [['Item', 'Qty', 'Amount'], ['Seats', '100', '$12,345.67']],
        ],
        'paragraphs' => ['Subtotal: $1,700.00', 'Subtotal: $1,750.00', 'Subtotal: $12,345.67', 'Total: $15,795.67'],
        'editor-untouched' => ['rendered' => true, 'unchanged' => true, 'in_output' => false],
        'control-each' => [['Seats', '5', '$500.00'], ['Onboarding', '1', '$1,200.00']],
        'fine-print-accepts' => ['validate' => 0, 'lint_errors' => 0],
    ];

    /** What each step is for, shown beside a failure. */
    private const WHY = [
        'inspect-clean' => 'a template with a $spread per model and an editor key must inspect clean at save time',
        'editor-bounded' => 'the editor key is bounded by its own limit, editorBytes, reported at /editor',
        'spread-alone' => 'a $spread per model must splice its group flat into blocks, a page break before every model but the first',
        'block-order' => 'the rendered blocks must be the title, then each model\'s group in order, then the total',
        'headings' => 'one heading per model, in the data\'s order',
        'tables' => 'one lines table per model, its rows a nested $each, its amounts written by the money filter',
        'paragraphs' => 'one subtotal per model, then the total',
        'editor-untouched' => 'the editor key is never read, never output and never changed, and the template still renders',
        'control-each' => 'a plain $each table, which every release renders',
        'fine-print-accepts' => 'fine-print must validate the rendered quote and lint it with no error',
    ];

    /** The rendered blocks: the title, each model's group (a break before all but the first), the total. */
    public static function expectedBlocks(): array
    {
        $blocks = ['heading'];
        foreach (self::MODELS as $i => $_) {
            $blocks = [...$blocks, ...($i === 0 ? [] : ['pageBreak']), ...self::GROUP];
        }

        return [...$blocks, 'paragraph'];
    }

    /**
     * @param  array<string,mixed>  $driver
     * @return array{steps: list<array{index:int, call:string, by:string, pass:bool, problems:list<string>, text:string}>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, int $offset = 0): array
    {
        $observed = is_array($driver['observations'] ?? null) ? $driver['observations'] : [];
        $steps = [];
        $failures = [];

        foreach (self::STEPS as $index => $call) {
            $problems = self::problems($call, $observed, $driver);
            $shown = match ($call) {
                'candidate-loaded' => ['version' => $driver['version'] ?? null, 'reference' => $driver['reference'] ?? null, 'fine_print' => $driver['fine_print'] ?? null],
                'page-count', 'page-per-model', 'money-on-the-page' => $observed['read-back'] ?? null,
                default => $observed[$call] ?? null,
            };
            $steps[] = ['index' => $offset + $index, 'call' => $call, 'by' => 'php', 'pass' => $problems === [], 'problems' => $problems,
                'text' => json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $call, 'step' => $offset + $index, 'detail' => $problem];
            }
        }

        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /**
     * @param  array<string,mixed>  $observed
     * @param  array<string,mixed>  $driver
     * @return list<string>
     */
    private static function problems(string $call, array $observed, array $driver): array
    {
        if ($call === 'candidate-loaded') {
            return (string) ($driver['version'] ?? '') === '' || (string) ($driver['reference'] ?? '') === ''
                ? ['the run did not record the fancy-template version and commit it loaded'] : [];
        }

        $key = in_array($call, ['page-count', 'page-per-model', 'money-on-the-page'], true) ? 'read-back' : $call;
        if (! array_key_exists($key, $observed)) {
            return ["never observed: the driver recorded nothing for {$key}"];
        }
        $got = $observed[$key];
        if (is_array($got) && isset($got['error'])) {
            return [(self::WHY[$call] ?? $call).'; it threw '.$got['error']];
        }

        if ($call === 'spread-alone' || $call === 'block-order') {
            $want = self::expectedBlocks();

            return $got === $want ? [] : [self::WHY[$call].': expected '.json_encode($want).', got '.json_encode($got)];
        }

        if ($call === 'page-count') {
            $count = (int) ($got['pageCount'] ?? 0);

            return $count === count(self::MODELS) ? [] : ['one page per model: expected '.count(self::MODELS).' pages, got '.$count];
        }

        if ($call === 'page-per-model') {
            $pages = is_array($got['pages'] ?? null) ? array_values($got['pages']) : [];
            $problems = [];
            foreach (self::MODELS as $i => $model) {
                $text = (string) ($pages[$i] ?? '');
                $on = array_values(array_filter(self::MODELS, static fn (string $m): bool => preg_match('/^'.preg_quote($m, '/').'$/m', $text) === 1));
                if ($on !== [$model]) {
                    $problems[] = 'page '.($i + 1).' must carry '.$model.' and no other model; it carries '.json_encode($on);
                }
            }

            return $problems;
        }

        if ($call === 'money-on-the-page') {
            $text = implode("\n", array_map('strval', is_array($got['pages'] ?? null) ? $got['pages'] : []));
            $missing = array_values(array_filter(self::MONEY, static fn (string $m): bool => preg_match('/(^|\s)'.preg_quote($m, '/').'(\s|$)/', $text) !== 1));

            return $missing === [] ? [] : ['the written PDF must show every amount as the money filter writes it; missing '.json_encode($missing)];
        }

        $want = self::EXPECTED[$call];
        if ($want === $got) {
            return [];
        }

        return [(isset(self::WHY[$call]) ? self::WHY[$call].': ' : '').'expected '.json_encode($want, JSON_UNESCAPED_SLASHES).', got '.json_encode($got, JSON_UNESCAPED_SLASHES)];
    }
}
