<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use Charlotte\Checks\PageChecks;

/**
 * The structural verdict of a kit site run, from the inspector's evidence:
 * checks 1 to 6 of the plan, every page at every width, plus every acceptance
 * item. Deterministic: no model is involved, and nothing here is a judgement.
 */
final class KitSiteVerdict
{
    /**
     * @param  array<string,mixed>  $inspection  lanes/node/kit-site/inspect.mjs result
     * @return list<array{check:string, page:?string, width:?int, detail:string}>
     */
    public static function failures(array $inspection, string $notFoundRoute = '/no-such-page'): array
    {
        $out = [];
        $add = static function (string $check, ?string $page, ?int $width, string $detail) use (&$out): void {
            $out[] = ['check' => $check, 'page' => $page, 'width' => $width, 'detail' => mb_substr($detail, 0, 600)];
        };

        foreach ($inspection['errors'] ?? [] as $error) {
            $add('inspector', null, null, (string) $error);
        }

        foreach ($inspection['pages'] ?? [] as $p) {
            [$route, $width, $c] = [(string) $p['route'], (int) $p['width'], $p['checks'] ?? []];
            if (isset($p['error'])) {
                $add('render', $route, $width, 'the page could not be inspected: '.$p['error']);
            }
            if (($c['ssr']['status'] ?? 0) !== 200) {
                $add('render', $route, $width, 'server answered '.($c['ssr']['status'] ?? 0));
            }
            foreach ($c['ssr']['missing'] ?? [] as $fact) {
                $add('render.ssr', $route, $width, "not in the server-rendered HTML: {$fact}");
            }
            foreach ($c['render']['missing'] ?? [] as $fact) {
                $add('render.dom', $route, $width, "not in the hydrated page: {$fact}");
            }
            if (($c['render']['overflow'] ?? false) === true) {
                $add('render.overflow', $route, $width, "scrolls horizontally: {$c['render']['scrollWidth']} px wide");
            }
            foreach ($c['render']['emptyIslands'] ?? [] as $island) {
                $add('render.island', $route, $width, "{$island} has no box");
            }
            foreach ($c['render']['missingIslands'] ?? [] as $island) {
                $add('render.island', $route, $width, "{$island} is not on the page");
            }
            // Declared invisible on purpose (HiddenIslands), and failed to prove its rule.
            foreach ($c['render']['hiddenIslands'] ?? [] as $hidden) {
                if (($hidden['ok'] ?? false) !== true) {
                    $add('render.island', $route, $width, "{$hidden['type']} has no box, and as a declared {$hidden['rule']} island it ".($hidden['detail'] ?? 'did not prove its rule'));
                }
            }
            foreach ($c['render']['hydrationErrors'] ?? [] as $m) {
                $add('render.hydration', $route, $width, $m);
            }
            foreach (['errors' => 'console.error', 'pageErrors' => 'pageerror', 'failed' => 'request failed', 'offOrigin' => 'off-origin request'] as $key => $label) {
                foreach ($c['console'][$key] ?? [] as $m) {
                    $add('console', $route, $width, "{$label}: {$m}");
                }
            }
            foreach ($c['axe']['serious'] ?? [] as $v) {
                $add('axe', $route, $width, "{$v['impact']} {$v['id']} on {$v['count']} node(s): {$v['help']}".(isset($v['nodes'][0]) ? " ({$v['nodes'][0]['target']})" : ''));
            }
            foreach ($c['contrast']['violations'] ?? [] as $v) {
                $add('contrast', $route, $width, "{$v['count']} node(s) below the contrast minimum".(isset($v['nodes'][0]) ? ": {$v['nodes'][0]['target']}" : ''));
            }
            $k = $c['keyboard'] ?? null;
            if (is_array($k)) {
                if (($k['exhausted'] ?? false) === true && ($k['unreached'] ?? []) !== []) {
                    // Not "unreached": the walk ran out of steps before the
                    // page let focus go, so it cannot say what Tab skips. (A
                    // walk that reached everything and then ran out is kept in
                    // the evidence as `exhausted`, as the trap check always did.)
                    $add('keyboard.walk', $route, $width, "the Tab walk used all {$k['limit']} steps without focus leaving the page (a focus trap, or more stops than the limit); "
                        .count($k['unreached']).' of '.$k['tabbable'].' not reached by then: '.implode('; ', array_slice($k['unreached'], 0, 4)));
                } elseif (($k['unreached'] ?? []) !== []) {
                    $add('keyboard', $route, $width, count($k['unreached']).' of '.$k['tabbable'].' interactive elements never reached by Tab: '.implode('; ', array_slice($k['unreached'], 0, 4)));
                }
                if (($k['trapped'] ?? false) === true) {
                    $add('keyboard.trap', $route, $width, 'focus is trapped: Tab never leaves a subset of the page');
                }
                if (($k['outOfOrder'] ?? 0) > 0) {
                    $add('keyboard.order', $route, $width, "{$k['outOfOrder']} Tab step(s) out of DOM order");
                }
                if (($k['focusInvisible'] ?? []) !== []) {
                    $add('keyboard.focus', $route, $width, 'no visible focus on: '.implode('; ', array_slice($k['focusInvisible'], 0, 4)));
                }
            }
        }

        foreach ($inspection['acceptance'] ?? [] as $a) {
            if (($a['pass'] ?? false) !== true) {
                $add('acceptance', null, null, "{$a['id']}: ".($a['detail'] ?? 'failed'));
            }
        }

        return $out;
    }

    /**
     * Charlotte's document contrast against axe's rendered contrast, per page.
     * A page one flags and the other passes is a disagreement: a finding
     * against whichever is wrong, never a silent win for either.
     *
     * @param  array<string,mixed>  $inspection
     * @param  array<string, array<string,mixed>>  $docs  route => PageDoc
     * @return list<array{page:string, charlotte:list<string>, axe:list<string>}>
     */
    public static function contrastDisagreements(array $inspection, array $docs): array
    {
        $out = [];
        foreach ($docs as $route => $doc) {
            $charlotte = [];
            foreach (PageChecks::check($doc) as $defect) {
                if (($defect['code'] ?? '') === 'contrast') {
                    $charlotte[] = (string) ($defect['node'] ?? '?');
                }
            }
            $axe = [];
            foreach ($inspection['pages'] ?? [] as $p) {
                if ($p['route'] === $route) {
                    foreach ($p['checks']['contrast']['violations'] ?? [] as $v) {
                        foreach ($v['nodes'] as $n) {
                            $axe[] = (string) $n['target'];
                        }
                    }
                }
            }
            $axe = array_values(array_unique($axe));
            if (($charlotte === []) !== ($axe === [])) {
                $out[] = ['page' => (string) $route, 'charlotte' => $charlotte, 'axe' => array_slice($axe, 0, 6)];
            }
        }

        return $out;
    }
}
