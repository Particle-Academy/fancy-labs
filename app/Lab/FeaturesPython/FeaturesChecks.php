<?php

declare(strict_types=1);

namespace App\Lab\FeaturesPython;

use App\Lab\LaravelHost\StepBook;

final class FeaturesChecks
{
    public const STEPS = ['host', 'metered-limit', 'entitlement', 'isolation-reset', 'guards', 'async'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['schema' => 'flabs.features-python.v1', 'errors' => [], 'host_stopped' => true] as $key => $want) {
            $book->is('host', $key, $capture[$key] ?? null, $want, 'the finite real Python HTTP host must finish and stop');
        }
        $book->is('host', 'exit', $exit, 0, 'partial or crashed consumers cannot pass');
        foreach ([
            'read' => [false, 0, 5, true], 'consume' => [true, 3, 2, true],
            'at-limit' => [true, 5, 0, false], 'exhausted' => [false, 5, 0, false],
            'other-user' => [true, 1, 4, true], 'other-period' => [true, 2, 3, true],
            'unlimited' => [true, 100, null, true], 'after-refusals' => [false, 0, 5, true],
        ] as $label => [$consumed, $used, $remaining, $canConsume]) {
            $call = (array) ($capture['calls'][$label] ?? []);
            $step = in_array($label, ['other-user', 'other-period'], true) ? 'isolation-reset' : 'metered-limit';
            $book->is($step, $label.' status', $call['status'] ?? null, 200, 'judge the real HTTP response');
            foreach (['consumed' => $consumed, 'used' => $used, 'remaining' => $remaining, 'can_consume' => $canConsume] as $key => $want) {
                $actual = array_key_exists($key, $call['body'] ?? []) ? $call['body'][$key] : 'missing';
                $book->is($step, $label.' '.$key, $actual, $want, 'quota reads do not write and refused consumption preserves the exact count');
            }
            $book->is('entitlement', $label.' entitlement', $call['body']['entitled'] ?? null, true, 'exhausted quota is still an entitlement; null remaining is unlimited');
        }
        foreach (['used' => 0, 'remaining' => 5, 'other_used' => 1, 'other_period_used' => 2] as $key => $want) {
            $book->is('isolation-reset', 'reset '.$key, $capture['calls']['reset']['body'][$key] ?? null, $want, 'reset only the selected subject and billing window');
        }
        $book->is('isolation-reset', 'reset status', $capture['calls']['reset']['status'] ?? null, 200, 'the renewal reset completed over HTTP');
        $book->is('guards', 'denied status', $capture['calls']['guard-denied']['status'] ?? null, 403, 'an ungranted feature is refused');
        $book->is('guards', 'denied keys', $capture['calls']['guard-denied']['body']['features'] ?? null, ['missing'], 'the refusal identifies its feature');
        $book->is('guards', 'denied error', $capture['calls']['guard-denied']['body']['error'] ?? null, 'FeatureAccessDeniedError', 'use the documented framework-free guard');
        $book->is('guards', 'OR status', $capture['calls']['guard-or']['status'] ?? null, 200, 'one enabled key is sufficient');
        $book->is('guards', 'OR result', $capture['calls']['guard-or']['body']['allowed'] ?? null, true, 'guard success must be observed');
        foreach (['float' => 'TypeError', 'bool' => 'TypeError', 'negative' => 'ValueError', 'callback' => 'FeatureCallbackSignatureError'] as $key => $want) {
            $book->is('guards', $key, $capture['refusals'][$key] ?? null, $want, 'invalid metering amounts and obsolete callback signatures refuse');
        }
        foreach (['first' => true, 'second' => true, 'third' => false, 'remaining' => 0, 'used' => 2, 'entitled' => true] as $key => $want) {
            $book->is('async', $key, $capture['async'][$key] ?? null, $want, 'the asynchronous public API enforces the same meter');
        }

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
