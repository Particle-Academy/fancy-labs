<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Gc\SafePaths;
use RuntimeException;

/** Validates post-return witnesses, not an import list or a provider's dependency closure. */
final class FmsHttpExecution
{
    private const MANAGER = 'ParticleAcademy\\Fms\\Services\\FeatureManager';

    private const MIDDLEWARE = 'ParticleAcademy\\Fms\\Http\\Middleware\\RequireFeature';

    public static function verify(array $events, string $host, array $selected, string $nonce, int $limit): array
    {
        if ($limit < 1 || ! array_is_list($events) || $events === [] || count($events) > $limit
            || preg_match('/^[0-9a-f]{64}$/D', $nonce) !== 1 || ! is_array($selected['files'] ?? null)) {
            throw new RuntimeException('FMS execution witnesses are absent or exceed their configured bound.');
        }
        $package = $host.'/vendor/particle-academy/laravel-fms';
        $paths = new SafePaths($package);
        if ((new SafePaths($host))->contained($package) === null) {
            throw new RuntimeException('FMS execution source is not an isolated installed package.');
        }
        $methods = [];
        $middleware = [];
        foreach ($events as $index => $event) {
            if (! is_array($event) || ($event['schema'] ?? null) !== 'flabs.fms-parent-return.v1'
                || ($event['index'] ?? null) !== $index + 1 || ($event['nonce_sha256'] ?? null) !== hash('sha256', $nonce)) {
                throw new RuntimeException('FMS execution witness belongs to a different run, phase or record order.');
            }
            $method = $event['method'] ?? null;
            if (! in_array($method, FmsHttpChecks::METHODS, true)
                || ($event['class'] ?? null) !== ($method === 'handle' ? self::MIDDLEWARE : self::MANAGER)) {
                throw new RuntimeException('FMS execution must name the actual selected parent method.');
            }
            $file = $event['file'] ?? null;
            $real = is_string($file) ? $paths->contained($file) : null;
            $relative = $real === null ? '' : substr($real, strlen((string) $paths->root()) + 1);
            $want = $selected['files'][$relative] ?? null;
            if ($real === null || ! is_file($real) || ! is_string($want)
                || ($event['sha256'] ?? null) !== $want || hash_file('sha256', $real) !== $want) {
                throw new RuntimeException('FMS execution did not use the selected candidate source bytes.');
            }
            if (! in_array($event['subject'] ?? null, ['one', 'two'], true)
                || ! in_array($event['feature'] ?? null, ['reports', 'exports'], true)
                || ! is_string($event['action'] ?? null) || $event['action'] === '') {
                throw new RuntimeException('FMS execution is missing its HTTP subject, action or feature.');
            }
            $value = $event['value'] ?? null;
            $valid = match ($method) {
                'canAccess', 'isEntitled', 'canConsume' => is_bool($value),
                'remaining' => array_key_exists('value', $event) && ($value === null || is_int($value)),
                'handle' => is_array($value) && array_keys($value) === ['status'] && in_array($value['status'], [200, 403], true),
            };
            if (! $valid) {
                throw new RuntimeException('FMS execution did not record the parent return value.');
            }
            $methods[$method] = true;
            if ($method === 'handle' && $event['feature'] === 'reports') {
                if ($event['subject'] === 'one' && $event['action'] === 'allow-one' && $value['status'] === 200) {
                    $middleware['allow'] = true;
                }
                if ($event['subject'] === 'two' && $event['action'] === 'deny-two' && $value['status'] === 403) {
                    $middleware['deny'] = true;
                }
            }
        }
        foreach (FmsHttpChecks::METHODS as $method) {
            if (! isset($methods[$method])) {
                throw new RuntimeException('FMS execution is missing parent method '.$method.'.');
            }
        }
        if (count($middleware) !== 2) {
            throw new RuntimeException('FMS execution must include both real feature middleware decisions.');
        }

        return ['methods' => FmsHttpChecks::METHODS, 'records' => count($events)];
    }
}
