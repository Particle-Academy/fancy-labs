<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/**
 * Kit islands that are invisible on purpose (resources/kit-site/hidden-islands.json),
 * each with the rule the inspector makes it prove instead of a box:
 * `visible-on-focus` (a SkipLink: focused from the keyboard, a box and a focus
 * ring) or `hidden-fields-only` (a builtin Captcha: nothing but hidden fields).
 *
 * Declared per island type, never as a blanket rule: an island not listed here
 * with no box is still render.island. It is the inspector's configuration, not
 * part of any brief, so changing it moves no approved test's digest.
 */
final class HiddenIslands
{
    public const RULES = ['visible-on-focus', 'hidden-fields-only'];

    /** @return array<string, array{rule:string, why:string, requires?:list<array{attribute:string, values:list<string>}>}> */
    public static function all(): array
    {
        $path = resource_path('kit-site/hidden-islands.json');
        $json = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        unset($json['$comment']);
        foreach ($json as $type => $entry) {
            if (! in_array($entry['rule'] ?? null, self::RULES, true) || trim((string) ($entry['why'] ?? '')) === '') {
                throw new RuntimeException("hidden-islands.json: {$type} needs a known rule and a reason.");
            }
        }

        return $json;
    }
}
