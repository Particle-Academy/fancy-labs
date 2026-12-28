<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/** Independent expectations for the finite HTTP consumer, not a subscription or race test. */
final class FmsHttpChecks implements PackageChecks
{
    public const REPO = 'laravel-feature-management-system';

    public const NAME = 'particle-academy/laravel-fms';

    public const STEPS = ['middleware-allow', 'middleware-deny', 'quota-serial', 'zero-entitlement', 'subject-isolation', 'own-execution', 'host-boots', 'versions'];

    public const METHODS = ['canAccess', 'isEntitled', 'canConsume', 'remaining', 'handle'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'the real feature middleware separates two subjects; serial app-persisted usage exhausts quota without removing entitlement, and selected parent methods execute.';
    }

    public static function evaluate(array $run, ?string $identityError = null): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        $live = (array) ($run['live'] ?? []);
        $allowed = self::response($book, 'middleware-allow', 'allowed', $live['allowed'] ?? null, 200);
        $book->is('middleware-allow', 'subject', $allowed['subject'] ?? null, 'one', 'the granted subject receives its report');
        $book->is('middleware-allow', 'reports', $allowed['reports'] ?? null, ['example-report'], 'the protected controller actually ran');

        $denied = self::response($book, 'middleware-deny', 'denied', $live['denied'] ?? null, 403);
        $book->is('middleware-deny', 'features', $denied['features'] ?? null, ['reports'], 'only the refused feature is named');
        $keys = array_keys($denied);
        sort($keys);
        $book->is('middleware-deny', 'body fields', $keys, ['features', 'message'], 'no other feature or subject data is disclosed');
        $message = $denied['message'] ?? null;
        $book->is('middleware-deny', 'message', is_string($message) && str_contains($message, 'reports')
            && ! str_contains($message, 'exports') && ! str_contains($message, 'internal-flag'), true, 'the denial names the requested feature, not the registry');

        $quota = (array) ($live['quota'] ?? []);
        $consumed = (array) ($live['consumed'] ?? []);
        $book->is('quota-serial', 'snapshot count', count($quota), 4, 'read before use and after each of three separate writes');
        $book->is('quota-serial', 'write count', count($consumed), 3, 'all three writes are observed');
        foreach ([3, 2, 1, 0] as $index => $want) {
            $body = self::response($book, 'quota-serial', 'quota '.$index, $quota[$index] ?? null, 200);
            $book->is('quota-serial', 'subject '.$index, $body['subject'] ?? null, 'one', 'usage belongs to the acting subject');
            $book->is('quota-serial', 'remaining '.$index, $body['remaining'] ?? null, $want, 'remaining decreases across real HTTP requests');
            foreach (['can_access' => true, 'is_entitled' => true, 'can_consume' => $want > 0] as $key => $expected) {
                $book->is('zero-entitlement', 'snapshot '.$index.' '.$key, $body[$key] ?? null, $expected, 'entitlement and consumption are different questions');
            }
            if ($index < 3) {
                $write = self::response($book, 'quota-serial', 'write '.$index, $consumed[$index] ?? null, 200);
                $book->is('quota-serial', 'written usage '.$index, $write, ['subject' => 'one', 'used' => $index + 1], 'the app persisted exactly one unit');
            }
        }
        $exhausted = self::response($book, 'zero-entitlement', 'exhausted', $live['exhausted'] ?? null, 403);
        $book->is('zero-entitlement', 'refused write', $exhausted,
            ['subject' => 'one', 'remaining' => 0, 'can_access' => true, 'is_entitled' => true, 'can_consume' => false],
            'a zero allowance refuses consumption while the granted feature stays entitled');

        foreach (['other_before' => ['two', 3], 'other_after' => ['two', 2], 'first_after_other' => ['one', 0]] as $key => [$subject, $remaining]) {
            $body = self::response($book, 'subject-isolation', $key, $live[$key] ?? null, 200);
            $book->is('subject-isolation', $key.' subject', $body['subject'] ?? null, $subject, 'the read uses the requested subject');
            $book->is('subject-isolation', $key.' remaining', $body['remaining'] ?? null, $remaining, 'the other subject does not take this allowance');
        }
        $other = self::response($book, 'subject-isolation', 'other write', $live['other_consumed'] ?? null, 200);
        $book->is('subject-isolation', 'other persisted write', $other, ['subject' => 'two', 'used' => 1], 'the second subject has its own persisted counter');
        $usage = self::response($book, 'subject-isolation', 'usage rows', $live['usage'] ?? null, 200);
        $book->is('subject-isolation', 'SQL counters', $usage, ['one' => 3, 'two' => 1], 'the refused write did not add a unit and subjects remain separate');

        foreach (['schema' => 'flabs.fms-http.v1', 'complete' => true, 'driver_exit' => 0, 'errors' => []] as $key => $want) {
            $book->is('own-execution', $key, $run[$key] ?? null, $want, 'a partial or failed driver cannot earn execution credit');
        }
        $execution = (array) ($run['execution'] ?? []);
        $methods = $execution['methods'] ?? [];
        $methods = is_array($methods) ? array_values(array_unique($methods)) : [];
        sort($methods);
        $expected = self::METHODS;
        sort($expected);
        $book->is('own-execution', 'parent methods', $methods, $expected, 'imports and provider registration are not feature decisions');
        $book->is('own-execution', 'calls', is_int($execution['records'] ?? null) && $execution['records'] >= count(self::METHODS), true, 'post-return parent-method witnesses are required');
        $book->is('own-execution', 'served fixture', $run['fixture_visible'] ?? null, true, 'the HTTP host must read its own seeded database');
        $book->hostBoots($run);
        $version = (array) ($run['versions'] ?? []);
        $book->is('versions', 'name', $version['name'] ?? null, self::NAME, 'the host identifies the package it installed');
        $book->is('versions', 'installed', $version['installed'] ?? null, true, 'an absent root cannot be certified');
        $book->is('versions', 'version', is_string($version['version'] ?? null) && $version['version'] !== '', true, 'the installed metadata must be recorded');
        if ($identityError !== null) {
            $book->problem('versions', $identityError);
        }

        return $book->result([]);
    }

    private static function response(StepBook $book, string $step, string $name, mixed $value, int $status): array
    {
        $value = is_array($value) ? $value : [];
        $book->is($step, $name.' status', $value['status'] ?? null, $status, 'the real HTTP route must have the promised status');
        $book->is($step, $name.' content type', is_string($value['type'] ?? null) && str_contains(strtolower($value['type']), 'application/json'), true, 'a JSON route must not be a framework error page');
        $body = is_string($value['body'] ?? null) ? json_decode($value['body'], true) : null;
        $book->is($step, $name.' JSON', is_array($body), true, 'the complete observed JSON response is needed');

        return is_array($body) ? $body : [];
    }
}
