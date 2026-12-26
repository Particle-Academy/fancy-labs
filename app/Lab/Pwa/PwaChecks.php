<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

use App\Lab\LaravelHost\StepBook;

/** Independent verdicts from finite browser observations, never driver pass flags. */
final class PwaChecks
{
    public const STEPS = ['first-control', 'update-waits', 'accept-update', 'multiple-tabs', 'offline', 'production-plugin', 'browser-health'];

    public static function evaluate(array $capture, int $driverExit): array
    {
        $book = new StepBook(self::STEPS, []);
        $expected = [
            'first-control' => ['first', ['navigations' => 0, 'input_after' => 'PWA unsaved draft', 'controlled' => true, 'build' => 'build-a']],
            'update-waits' => ['waiting', ['worker_waiting' => true, 'update_available' => true, 'navigations' => 0, 'build' => 'build-a']],
            'accept-update' => ['accepted', ['navigations' => 1, 'build' => 'build-b', 'controlled' => true]],
            'multiple-tabs' => ['tabs', ['before' => ['build-a', 'build-a'], 'after' => ['build-b', 'build-b'], 'before_navigations' => [0, 0], 'navigations' => [1, 1], 'waiting' => [true, true]]],
            'offline' => ['offline', ['opened' => true, 'build' => 'build-b', 'controlled' => true]],
            'production-plugin' => ['plugin', ['manifest' => true, 'worker' => true, 'distinct_workers' => true]],
        ];
        foreach ($expected as $step => [$section, $fields]) {
            $book->look($step);
            foreach ($fields as $field => $value) {
                $book->is($step, $section.' '.$field, $capture[$section][$field] ?? null, $value, 'the real browser observes the production PWA contract');
            }
        }
        $book->look('browser-health');
        $book->is('browser-health', 'schema', $capture['schema'] ?? null, 'flabs.pwa-lifecycle.v1', 'only the named capture protocol counts');
        $book->is('browser-health', 'driver exit', $driverExit, 0, 'a partial or failed driver never passes');
        $book->is('browser-health', 'console errors', $capture['console_errors'] ?? null, [], 'unexpected browser errors fail');
        $book->is('browser-health', 'external requests', $capture['external_requests'] ?? null, [], 'the host stays on its owned loopback origin');

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
