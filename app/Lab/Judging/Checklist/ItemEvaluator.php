<?php

declare(strict_types=1);

namespace App\Lab\Judging\Checklist;

use App\Lab\Judging\Artifacts\ArtifactPack;

/**
 * Executable checklist items, decided by code.
 *
 * - A brief acceptance item reads its predicate's result from the inspector,
 *   by id. A missing result is a FAIL marked unmeasured, never a pass.
 * - A change-request item may carry a predicate a tester can write without the
 *   inspector: `text_present` / `text_absent` {route, text} against the
 *   hydrated HTML, or `route_status` {route, status} against the first byte.
 *
 * p is 1 (pass) or 0 (fail); partial is a judged verdict only.
 */
final class ItemEvaluator
{
    public const CR_PREDICATES = ['text_present', 'text_absent', 'route_status'];

    /** @return array{id:string, p:float, basis:string, detail:string, unmeasured?:bool} */
    public static function evaluate(array $item, array $inspection, ArtifactPack $pack): array
    {
        $pred = $item['predicate'] ?? null;
        $out = static fn (bool $pass, string $detail, bool $unmeasured = false): array => ['id' => $item['id'], 'p' => $pass ? 1.0 : 0.0, 'basis' => 'code', 'detail' => mb_substr($detail, 0, 400)] + ($unmeasured ? ['unmeasured' => true] : []);

        if (! is_array($pred)) {
            return $out(false, 'not an executable item', true);
        }
        $type = (string) ($pred['type'] ?? '');
        if (in_array($type, self::CR_PREDICATES, true)) {
            $route = (string) ($pred['route'] ?? '');
            if ($type === 'route_status') {
                $status = $pack->route($route)['ssr']['status'] ?? null;
                if ($status === null) {
                    foreach ($pack->measures['site']['links'] ?? [] as $l) {
                        if ($l['path'] === $route) {
                            $status = $l['status'];
                        }
                    }
                }

                return $status === null ? $out(false, "{$route} was not requested", true) : $out((int) $status === (int) $pred['status'], "{$route} answered {$status}");
            }
            if (! $pack->has("html/{$route}")) {
                return $out(false, "no rendered HTML for {$route}", true);
            }
            $found = str_contains(self::text($pack->read("html/{$route}")), self::norm((string) $pred['text']));

            return $type === 'text_present'
                ? $out($found, $found ? "found on {$route}" : "not on {$route}")
                : $out(! $found, $found ? "still on {$route}" : "absent from {$route}");
        }
        foreach ($inspection['acceptance'] ?? [] as $a) {
            if (($a['id'] ?? null) === $item['id']) {
                return $out(($a['pass'] ?? false) === true, (string) ($a['detail'] ?? ''));
            }
        }

        return $out(false, 'the inspector has no result for this item', true);
    }

    /** The page's visible text as a reader sees it: case and punctuation kept, whitespace collapsed. */
    public static function readable(string $html): string
    {
        $html = preg_replace('/<(script|style)\b[\s\S]*?<\/\1>/i', ' ', $html) ?? '';
        $html = preg_replace('/<(br|p|div|li|h[1-6]|section|header|footer|nav|tr)\b[^>]*>/i', "\n", $html) ?? '';

        return trim(preg_replace('/[ \t]+/u', ' ', preg_replace('/\s*\n\s*/u', "\n", html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) ?? '') ?? '');
    }

    public static function text(string $html): string
    {
        $html = preg_replace('/<(script|style)\b[\s\S]*?<\/\1>/i', ' ', $html) ?? '';

        return self::norm(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    private static function norm(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));
    }
}
