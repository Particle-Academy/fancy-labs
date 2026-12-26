<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

/**
 * The browser a run record names: the configured channel when one is set,
 * otherwise the version of the Playwright the lanes import
 * (`lab.kit_site.playwright`), read from its package.json. Never typed: the
 * estate pins one Playwright (.ai/tools/playwright-version in the envelope) and
 * moves it as Genie's hosted browsers move.
 */
final class BrowserLabel
{
    public static function current(): string
    {
        $channel = (string) config('lab.kit_site.channel');
        if ($channel !== '') {
            return $channel;
        }

        return 'playwright-'.(self::version() ?? 'unknown').' chromium_headless_shell';
    }

    public static function version(): ?string
    {
        $manifest = dirname((string) config('lab.kit_site.playwright')).'/package.json';
        if (! is_file($manifest)) {
            return null;
        }
        $version = json_decode((string) file_get_contents($manifest), true)['version'] ?? null;

        return is_string($version) && $version !== '' ? $version : null;
    }
}
