<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use App\Lab\Gc\SafePaths;

final class ScreensPackages
{
    public const REPO = 'fancy-screens';

    public const NAME = '@particle-academy/fancy-screens';

    public static function all(): array
    {
        return [self::REPO => ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node']];
    }

    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }

    /** Root validation is shared by installation; it does not evaluate lane limits. */
    public static function root(): string
    {
        $root = config('lab.screens.root', storage_path('app/screens'));
        $normalized = is_string($root) ? str_replace('\\', '/', $root) : '';
        if (! is_string($root) || trim($root) !== $root || preg_match('/[\x00-\x1f\x7f]/', $root)
            || ! preg_match('~^(?:[A-Za-z]:/|/(?!/))~', $normalized)
            || preg_match('~^(?:[A-Za-z]:)?/+$~', $normalized)
            || array_intersect(explode('/', $normalized), ['.', '..']) !== []) {
            throw new \RuntimeException('The screens root must be a non-root absolute local directory without traversal.');
        }
        for ($ancestor = rtrim($normalized, '/'); dirname($ancestor) !== $ancestor; $ancestor = dirname($ancestor)) {
            if (SafePaths::isLink($ancestor) || is_file($ancestor)) {
                throw new \RuntimeException('The screens root cannot pass through a link or a file.');
            }
        }

        return $root;
    }

    /** Records and GC omit an invalid Screens root without disabling other instruments. */
    public static function availableRoot(): ?string
    {
        try {
            return self::root();
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** Existing local fixture directories only; never follow a fixture junction. */
    public static function fixtures(): array
    {
        $root = self::availableRoot();
        if ($root === null || SafePaths::isLink($root.'/fixture')) {
            return [];
        }
        $safe = new SafePaths($root);

        return array_values(array_filter(glob($root.'/fixture/*', GLOB_ONLYDIR) ?: [],
            static fn (string $dir): bool => $safe->contained($dir) !== null));
    }

    public static function config(): array
    {
        $config = ['root' => self::root()];
        foreach (['timeout' => 120, 'action_timeout_ms' => 10000, 'ssr_timeout_ms' => 10000,
            'diagnostic_limit' => 20, 'diagnostic_chars' => 1000, 'settle_frames' => 30, 'stable_frames' => 3, 'quiet_window_ms' => 750] as $key => $default) {
            $value = config('lab.screens.'.$key, $default);
            if (! is_int($value) || $value < 1) {
                throw new \RuntimeException('The screens limit must be a positive integer: '.$key);
            }
            $config[$key] = $value;
        }
        if ($config['stable_frames'] > $config['settle_frames']) {
            throw new \RuntimeException('The screens stable frame count exceeds its observation window.');
        }

        return $config;
    }
}
