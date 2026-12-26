<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use RuntimeException;

/** Lock movement needs a candidate dependency or a positively proven advisory block. */
final class AdvisorLockChanges
{
    public static function verify(array $before, array $after, array $candidates, callable $required, array $advisories = []): array
    {
        $old = self::packages($before);
        $new = self::packages($after);
        $selected = array_column($candidates, 'name');
        $reachable = self::reachable($selected, $old, $new);
        $security = [];
        $blocked = [];
        foreach ($advisories as $name => $ids) {
            if ($ids !== [] && isset($old[$name]) && $old[$name]['scope'] === 'packages'
                && (! isset($new[$name]) || $new[$name]['scope'] === 'packages')
                && self::normalize($old[$name]) !== self::normalize($new[$name] ?? null)) {
                $blocked[$name] = $required($name, $old[$name]['package'], $ids);
                if ($blocked[$name]) {
                    $security[] = $name;
                }
            }
        }
        $securityReachable = self::reachable($security, $old, $new);
        $names = array_unique([...array_keys($old), ...array_keys($new)]);
        sort($names);
        $diff = [];
        foreach ($names as $name) {
            $previous = $old[$name] ?? null;
            $current = $new[$name] ?? null;
            if (self::normalize($previous) === self::normalize($current)) {
                continue;
            }
            $reason = 'selected candidate';
            $ids = [];
            if (! in_array($name, $selected, true)) {
                if (($previous['scope'] ?? $current['scope'] ?? null) !== 'packages'
                    || ($current !== null && $current['scope'] !== 'packages')) {
                    throw new RuntimeException('Unrelated advisor lock change: '.$name.'. Paid execution refused.');
                }
                if (isset($reachable[$name])) {
                    $needed = $required($name, $previous['package'] ?? null, []);
                    $reason = 'candidate dependency; original state conflicts in a constrained Composer solve';
                } elseif (isset($advisories[$name]) && $advisories[$name] !== []) {
                    $needed = $blocked[$name] ?? false;
                    $ids = $advisories[$name];
                    $reason = 'advisory block; original state is refused for the recorded advisory ids';
                } elseif (isset($securityReachable[$name])) {
                    $needed = $required($name, $previous['package'] ?? null, []);
                    $reason = 'advisory fix dependency; original state conflicts in a constrained Composer solve';
                } else {
                    throw new RuntimeException('Unrelated advisor lock change: '.$name.'. Paid execution refused.');
                }
                if (! $needed) {
                    throw new RuntimeException('Unnecessary advisor lock change: '.$name.'; no required dependency or advisory block proves this movement. Paid execution refused.');
                }
            }
            $diff[] = ['name' => $name, 'reason' => $reason, 'advisory_ids' => $ids, 'before' => $previous, 'after' => $current];
        }

        return $diff;
    }

    private static function reachable(array $roots, array $old, array $new): array
    {
        $reachable = array_fill_keys($roots, true);
        $pending = $roots;
        while ($pending !== []) {
            $name = array_shift($pending);
            $package = $new[$name]['package'] ?? $old[$name]['package'] ?? [];
            foreach (array_keys(($package['require'] ?? []) + ($package['conflict'] ?? []) + ($package['replace'] ?? [])) as $dependency) {
                $providers = isset($new[$dependency]) || isset($old[$dependency]) ? [$dependency] : [];
                foreach ($new + $old as $provider => $record) {
                    if (isset($record['package']['provide'][$dependency]) || isset($record['package']['replace'][$dependency])) {
                        $providers[] = $provider;
                    }
                }
                foreach ($providers as $provider) {
                    if (! isset($reachable[$provider])) {
                        $reachable[$provider] = true;
                        $pending[] = $provider;
                    }
                }
            }
        }

        return $reachable;
    }

    private static function packages(array $lock): array
    {
        $packages = [];
        foreach (['packages', 'packages-dev'] as $scope) {
            foreach ($lock[$scope] ?? [] as $package) {
                $packages[$package['name']] = ['scope' => $scope, 'package' => $package];
            }
        }

        return $packages;
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }
            $value = array_map(self::normalize(...), $value);
        }

        return $value;
    }
}
