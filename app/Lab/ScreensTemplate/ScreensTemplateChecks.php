<?php

declare(strict_types=1);

namespace App\Lab\ScreensTemplate;

use App\Lab\LaravelHost\StepBook;

/** Expected answers are authored in saved.json; browser observations contain no verdicts. */
final class ScreensTemplateChecks
{
    public const STEPS = ['tree-parity', 'text', 'markdown', 'chart-gap', 'refused-field', 'browser-health'];

    public static function evaluate(array $capture, int $exit): array
    {
        $spec = json_decode((string) file_get_contents(base_path('lanes/screens-template/saved.json')), true, flags: JSON_THROW_ON_ERROR);
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['php', 'node'] as $runtime) {
            $result = $capture[$runtime] ?? [];
            $book->is('tree-parity', $runtime.' filled tree', $result['document'] ?? null, $spec['expected'], 'the saved template has the authored output');
            $book->is('refused-field', $runtime.' unsafe refusal', $result['refused'] ?? null,
                ['code' => 'TOKEN_UNSAFE_FIELD', 'path' => '/document/children/0/props/href'], 'unsafe props are refused at the original token before rendering');
            $book->is('refused-field', $runtime.' unsafe render', $result['rendered_unsafe'] ?? null, false, 'no unsafe schema reached the browser');
            $view = $capture['browser'][$runtime] ?? [];
            $book->is('text', $runtime.' visible text', $view['title'] ?? null, 'A saved screen', 'the kit rendered the filled title');
            $book->is('markdown', $runtime.' authored emphasis', $view['strong'] ?? null, ['Saved screen'], 'author markup is rendered');
            $book->is('markdown', $runtime.' filled literal', $view['markdown_text'] ?? null, 'Saved screen <not markup> *literal*', 'filled punctuation stays literal');
            $book->is('markdown', $runtime.' unsafe HTML', $view['unsafe_elements'] ?? null, 0, 'filled text did not create an element');
            $chart = $view['chart'] ?? [];
            $book->is('chart-gap', $runtime.' category labels', $chart['labels'] ?? null, ['Alpha', 'Missing', 'Zero', 'Delta'], 'the missing measurement keeps its label and slot');
            $dots = $chart['dots'] ?? null;
            $labels = $chart['label_x'] ?? null;
            $paths = $chart['paths'] ?? null;
            $tolerance = (float) config('lab.screens_template.geometry_tolerance', 1);
            $geometry = is_array($dots) && count($dots) === 3 && is_array($labels) && count($labels) === 4
                && is_array($paths) && $paths !== [] && ! preg_match('/NaN|Infinity/', implode(' ', $paths));
            if ($geometry) {
                foreach ([0, 2, 3] as $point => $label) {
                    $geometry = $geometry && is_numeric($dots[$point]['x'] ?? null) && is_numeric($dots[$point]['y'] ?? null)
                        && is_numeric($labels[$label]) && abs($dots[$point]['x'] - $labels[$label]) <= $tolerance;
                }
                $geometry = $geometry && $dots[1]['y'] > $dots[0]['y'] && $dots[0]['y'] > $dots[2]['y'];
                $samples = $chart['path_samples'] ?? null;
                $geometry = $geometry && is_array($samples) && count($samples) >= (int) config('lab.screens_template.path_samples', 17);
                foreach (is_array($samples) ? $samples : [] as $point) {
                    $geometry = $geometry && is_numeric($point['x'] ?? null) && is_numeric($point['y'] ?? null)
                        && ! ($point['x'] > $labels[0] + $tolerance && $point['x'] < $labels[2] - $tolerance);
                }
            }
            if (! $geometry) {
                $book->problem('chart-gap', $runtime.' needs three finite dots at the present-value slots, a real zero and no line across the missing slot');
            }
            $accessible = (string) ($chart['accessible'] ?? '');
            if (! str_contains($accessible, 'Missing') || ! str_contains($accessible, 'no value') || ! str_contains($accessible, 'Zero') || ! str_contains($accessible, '0')) {
                $book->problem('chart-gap', $runtime.' chart accessibility does not distinguish missing from zero');
            }
            if (preg_match('/NaN|Infinity/', (string) ($chart['text'] ?? ''))) {
                $book->problem('chart-gap', $runtime.' exposes a non-finite value');
            }
        }
        if ($exit !== 0) {
            $book->problem('browser-health', 'The finite driver exited '.$exit);
        }
        $book->is('browser-health', 'console errors', $capture['console_errors'] ?? null, [], 'unexpected browser errors fail');
        $book->is('browser-health', 'external requests', $capture['external_requests'] ?? null, [], 'the fixture stays on loopback');

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
