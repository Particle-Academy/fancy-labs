<?php

declare(strict_types=1);

namespace App\Lab\Devtools;

use App\Lab\LaravelHost\StepBook;

/** Re-judges raw browser observations; the browser never supplies a pass flag. */
final class DevtoolsChecks
{
    public const STEPS = ['mounting', 'problems', 'activity', 'adapters', 'bridge-redaction', 'browser-diagnostics', 'render-boundary', 'theme-tokens', 'browser-health'];

    public static function evaluate(array $capture, int $driverExit): array
    {
        $spec = json_decode((string) file_get_contents(base_path('lanes/devtools/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
        $book = new StepBook(self::STEPS, []);
        $book->look('mounting');
        $book->is('mounting', 'import only', $capture['initial_panels'] ?? null, 0, 'the package does not mount itself');
        foreach (['light', 'dark'] as $theme) {
            $o = $capture['themes'][$theme] ?? null;
            foreach (self::STEPS as $step) {
                $book->look($step);
            }
            if (! is_array($o)) {
                foreach (self::STEPS as $step) {
                    $book->problem($step, $theme.' host was not observed');
                }

                continue;
            }
            foreach (['launcher' => 1, 'panels' => 1] as $key => $count) {
                $book->is('mounting', $theme.' '.$key, $o[$key] ?? null, $count, 'exactly one real launcher and panel are available');
            }
            $book->is('theme-tokens', $theme.' host canvas', $o['host_background'] ?? null, $theme === 'light' ? 'rgb(250, 250, 250)' : 'rgb(5, 8, 12)', 'both actual host themes were driven');
            $book->is('problems', $theme.' structured problem', $o['problem_titles'] ?? null, ['Lab structured problem'], 'the reported problem is rendered');
            $book->is('problems', $theme.' acknowledgement', $o['acknowledged'] ?? null, true, 'the UI acknowledged the same problem for agents');
            if (! str_contains((string) ($o['activity_text'] ?? ''), 'lab: proposed change')) {
                $book->problem('activity', $theme.' did not render the Human+ activity');
            }
            $book->is('adapters', $theme.' adapter isolation', $o['adapters'] ?? null, ['good', 'broken', 'fancy-query', 'timeline'], 'one adapter failure leaves all snapshots visible');
            $book->is('adapters', $theme.' isolated failure', $o['adapter_error'] ?? null, 'Lab adapter failure', 'the broken adapter names its error');
            foreach (['Good adapter', 'Broken adapter', 'Lab adapter failure'] as $text) {
                if (! str_contains((string) ($o['adapter_text'] ?? ''), $text)) {
                    $book->problem('adapters', $theme.' did not render '.$text);
                }
            }
            $book->is('adapters', $theme.' query adapter', $o['query']['summary'] ?? null, ['queries' => 2, 'fetching' => 1, 'stale' => 1, 'errors' => 1], 'query state is normalized');
            $book->is('adapters', $theme.' timeline', $o['timeline_events'] ?? null, ['middle', 'last'], 'the bounded timeline keeps the newest two events');
            $book->is('adapters', $theme.' unregister', $o['after_unregister'] ?? null, ['broken', 'fancy-query', 'timeline'], 'unregister removes only the intended adapter');
            if (! is_array($o['bridge'] ?? null) || ($o['bridge'] ?? null) !== ($o['store_export'] ?? null)
                || str_contains(json_encode($o['bridge'] ?? []), 'lab-secret-canary')) {
                $book->problem('bridge-redaction', $theme.' agent and store exports differ or leak the synthetic secret');
            }
            foreach (['problems', 'activity'] as $key) {
                $book->is('bridge-redaction', $theme.' clear '.$key, $o['after_clear'][$key] ?? null, [], 'agent clear reaches the shared store');
            }
            $book->is('browser-diagnostics', $theme.' browser events', $o['browser_titles'] ?? null, ['Lab browser event', 'Lab promise rejection'], 'both browser diagnostics reach the store');
            $book->is('browser-diagnostics', $theme.' listener cleanup', $o['after_diagnostics_cleanup'] ?? null, ['Lab browser event', 'Lab promise rejection'], 'removed listeners do not record another event');
            $book->is('render-boundary', $theme.' fallback', $o['fallback_text'] ?? null, 'Lab fallback', 'the host fallback survives the React render error');
            $problems = $o['render_problems'] ?? [];
            if (array_filter(is_array($problems) ? $problems : [], static fn (array $p): bool => ($p['source'] ?? null) === 'react' && ($p['title'] ?? null) === 'Lab render failure') === []) {
                $book->problem('render-boundary', $theme.' did not record the React failure');
            }
            foreach ($spec['palettes'][$theme] as $key => $colour) {
                $book->is('theme-tokens', $theme.' '.$key, $o['palette'][$key] ?? null, $colour, 'the panel reads the documented root dark-role token');
            }
            $book->is('theme-tokens', $theme.' override', $o['override_background'] ?? null, $spec['override_background'], 'an explicit panel variable wins');
            $book->is('theme-tokens', $theme.' wrapper', $o['wrapper_background'] ?? null, $spec['palettes'][$theme]['background'], 'wrapper tokens do not replace root-resolved values');
            $book->is('theme-tokens', $theme.' fallback', $o['fallback_background'] ?? null, $spec['fallback_background'], 'the documented original fallback remains');
        }
        $book->look('browser-health');
        if ($driverExit !== 0) {
            $book->problem('browser-health', 'the finite driver exited '.$driverExit);
        }
        if (! is_array($capture['console_errors'] ?? null) || array_filter($capture['console_errors'] ?? [], static fn (string $e): bool => ! str_contains($e, 'Lab render failure')) !== []) {
            $book->problem('browser-health', 'unexpected browser errors, or missing diagnostics');
        }
        $book->is('browser-health', 'external requests', $capture['external_requests'] ?? null, [], 'the consumer stays on its loopback origin');

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
