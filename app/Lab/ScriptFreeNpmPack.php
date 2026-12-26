<?php

declare(strict_types=1);

namespace App\Lab;

use Closure;
use RuntimeException;

/** Preserve npm's artifact, refusing versions that cannot honor script suppression. */
final class ScriptFreeNpmPack
{
    // pacote fixed prepare in 20.0.0; npm's first stable inclusion was 11.0.0.
    // The owner's verified floor matches the live/CI toolchain, not that oldest
    // release. This security floor has no downgrade or unsafe fallback.
    public const MINIMUM_VERSION = '11.19.1';

    /** @param Closure(array): string $run */
    public static function assertSupported(string $npm, Closure $run): void
    {
        $version = trim($run([$npm, '--version']));
        if (preg_match('/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/', $version) !== 1
            || version_compare($version, self::MINIMUM_VERSION, '<')) {
            throw new RuntimeException('Cannot pack candidates with npm '.($version === '' ? '(empty version)' : $version)
                .': npm '.self::MINIMUM_VERSION.' or later is required to honor --ignore-scripts; nothing was packed.');
        }

    }

    /** @param Closure(array): string $run @return list<array<string,mixed>>|null */
    public static function run(string $npm, string $destination, Closure $run): ?array
    {
        self::assertSupported($npm, $run);

        return NpmPackOutput::entries($run([$npm, 'pack', '--json', '--ignore-scripts', '--workspaces=false', '--pack-destination', $destination]));
    }
}
