<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/**
 * The `-kit-v1` whole-site briefs (database/data/site_kit_briefs.php), and their
 * acceptance lists flattened into typed predicates the browser inspector runs.
 *
 * | type | what it asserts |
 * |---|---|
 * | fact | the text is in the page: in the SSR first byte and in the hydrated DOM |
 * | island | the page has that kit island, with a box, and it works by keyboard |
 * | catalogue | every listed kit island type is on the page and mounted, at 375, 768 and 1280 px, with no console or page error, no horizontal overflow and no serious axe violation (every-component-kit-v1) |
 * | form | the fields exist; an empty submit is refused and stores nothing; a valid submit stores one row and lands on `success` |
 * | consent | no analytics beacon before Accept; Escape closes the preferences dialog |
 * | route | the path answers with the status |
 * | seo | the well-known file answers 200 and contains each string |
 * | chart | the page has at least `min` rendered charts |
 * | hostile | nothing in the page executed, and no link goes to `forbidden_link` |
 * | reaction | the first reaction control of `mode` opens on click, stays open on mouse-leave, toggles `keys` by the mode's rule, closes on Escape with focus back on its trigger, opens from the keyboard, and closes on an outside click |
 * | redraw | on `page`, the `before` texts show; setting page input `input` to `value` re-requests the data without a navigation, and the `expect` texts show and the `gone` texts do not, with no console error |
 * | chunk | the script chunk holding `module` (matched against its source map) loads on `page`, where a chart draws, and on no other page of the site |
 * | html | the first byte of each of `pages` is valid HTML: zero html-validate errors, measured by the judging sidecar's own G9 gate (lanes/node/judging/gates.mjs) |
 */
final class KitBriefs
{
    /** The keys of react-fancy's DEFAULT_CONTENT_REACTIONS, in its order (docs/ContentReaction.md). */
    public const DEFAULT_REACTIONS = ['strongly-agree', 'like', 'love', 'insightful', 'funny', 'sad', 'angry', 'dislike'];

    /** @var list<array<string,mixed>>|null */
    private static ?array $briefs = null;

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/site_kit_briefs.php');
    }

    /** @return array<string,mixed> */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No kit site brief {$slug}.");
    }

    public static function isKitBrief(?string $slug): bool
    {
        return $slug !== null && in_array($slug, array_column(self::all(), 'slug'), true);
    }

    /**
     * @param  array<string,mixed>  $brief
     * @return list<array<string,mixed>>
     */
    public static function acceptance(array $brief): array
    {
        $a = $brief['acceptance'];
        $out = [];

        foreach ($a['facts'] ?? [] as $page => $texts) {
            foreach (array_values($texts) as $i => $text) {
                $out[] = ['id' => "fact:{$page}:".($i + 1), 'type' => 'fact', 'page' => $page, 'text' => $text];
            }
        }
        foreach ($a['islands'] ?? [] as $page => $islands) {
            foreach ($islands as $island) {
                $out[] = ['id' => "island:{$page}:{$island}", 'type' => 'island', 'page' => $page, 'island' => $island];
            }
        }
        foreach ($a['catalogue'] ?? [] as $page => $types) {
            $out[] = ['id' => "catalogue:{$page}", 'type' => 'catalogue', 'page' => $page, 'types' => array_values($types), 'widths' => [375, 768, 1280]];
        }
        foreach ($a['forms'] ?? [] as $form) {
            $out[] = ['id' => "form:{$form['page']}:{$form['form']}", 'type' => 'form'] + $form + ['captcha' => false];
        }
        if (isset($a['consent'])) {
            $out[] = ['id' => "consent:{$a['consent']}", 'type' => 'consent', 'page' => $a['consent']];
        }
        foreach ($a['routes'] ?? [] as $route) {
            $out[] = ['id' => "route:{$route['path']}", 'type' => 'route'] + $route;
        }
        foreach ($a['seo'] ?? [] as $seo) {
            $out[] = ['id' => "seo:{$seo['path']}", 'type' => 'seo'] + $seo;
        }
        foreach ($a['charts'] ?? [] as $chart) {
            $out[] = ['id' => "chart:{$chart['page']}", 'type' => 'chart'] + $chart;
        }
        foreach ($a['reactions'] ?? [] as $reaction) {
            $out[] = ['id' => "reaction:{$reaction['page']}:{$reaction['mode']}", 'type' => 'reaction'] + $reaction;
        }
        foreach ($a['redraws'] ?? [] as $redraw) {
            $out[] = ['id' => "redraw:{$redraw['page']}:{$redraw['input']}", 'type' => 'redraw'] + $redraw + ['before' => [], 'expect' => [], 'gone' => []];
        }
        foreach ($a['chunks'] ?? [] as $chunk) {
            $out[] = ['id' => "chunk:{$chunk['page']}", 'type' => 'chunk', 'pages' => array_values(array_column($brief['reference']['pages'] ?? [], 'route'))] + $chunk;
        }
        if (isset($a['html'])) {
            $out[] = ['id' => 'html:site', 'type' => 'html', 'pages' => array_values($a['html'])];
        }
        foreach ($a['hostile'] ?? [] as $hostile) {
            $out[] = ['id' => "hostile:{$hostile['page']}", 'type' => 'hostile'] + $hostile;
        }

        return $out;
    }

    /** A stable hash of a brief's acceptance list, recorded on every run that judged against it. */
    public static function acceptanceDigest(array $brief): string
    {
        return hash('sha256', json_encode(self::acceptance($brief), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
