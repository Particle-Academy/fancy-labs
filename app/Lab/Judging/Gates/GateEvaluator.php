<?php

declare(strict_types=1);

namespace App\Lab\Judging\Gates;

/**
 * The twelve hard gates (research 7.2), decided by code from evidence:
 *
 * - the kit-site inspector's result (lanes/node/kit-site/inspect.mjs), for the
 *   console, axe and contrast, which it already measures;
 * - the judging sidecar's result (lanes/node/judging/gates.mjs), for the rest;
 * - the site's own documents, for kit exclusivity.
 *
 * A gate is `pass`, `fail` or `not_measured`. Not measured is never a pass: a
 * missing validator or an absent CLS reading blocks DONE exactly as a failure
 * does, because "we did not look" and "it is fine" must not read the same.
 * (`partial` is in the vocabulary for a gate measured incompletely by owner
 * decision; nothing emits it today since html-validate was approved.)
 */
final class GateEvaluator
{
    public const GATES = [
        'G1' => ['name' => 'Builds and serves', 'anchor' => 'Vision2Web DSR'],
        'G2' => ['name' => 'Every route 200, real SSR', 'anchor' => 'SSR / crawlability'],
        'G3' => ['name' => 'Briefed routes exist', 'anchor' => 'brief'],
        'G4' => ['name' => 'Shared chrome', 'anchor' => 'Vision2Web L2 cross-page linkage'],
        'G5' => ['name' => 'No broken links', 'anchor' => 'standard'],
        'G6' => ['name' => 'Clean console', 'anchor' => 'SSR'],
        'G7' => ['name' => 'Accessibility floor', 'anchor' => 'WCAG 2.2 via axe-core'],
        'G8' => ['name' => 'Reflow at 320 and 375', 'anchor' => 'WCAG 1.4.10'],
        'G9' => ['name' => 'HTML validity', 'anchor' => 'html-validate (standard preset)'],
        'G10' => ['name' => 'SEO basics', 'anchor' => 'standard'],
        'G11' => ['name' => 'Layout stability (CLS <= 0.1, median of 3)', 'anchor' => 'Core Web Vitals'],
        'G12' => ['name' => 'Kit exclusivity', 'anchor' => 'RULES.md rule 2, Fancy Exclusive'],
    ];

    public const CLS_MAX = 0.1;

    /**
     * @param  array{served:bool, error:?string}  $collection
     * @param  array<string,mixed>  $inspection
     * @param  array<string,mixed>  $measures
     * @param  array<string,mixed>  $site  site.json
     * @param  list<string>  $briefedRoutes
     * @param  list<string>  $nodeTypes  the node types a kit site may use
     * @return list<array{id:string, name:string, status:string, detail:string, evidence:array}>
     */
    public static function evaluate(array $collection, array $inspection, array $measures, array $site, array $briefedRoutes, array $nodeTypes): array
    {
        $routes = $measures['routes'] ?? [];
        $out = [];
        $gate = static function (string $id, string $status, string $detail, array $evidence = []) use (&$out): void {
            $out[] = ['id' => $id, 'name' => self::GATES[$id]['name'], 'status' => $status, 'detail' => mb_substr($detail, 0, 1000), 'evidence' => $evidence];
        };
        $fails = static fn (array $problems): string => $problems === [] ? 'pass' : 'fail';

        // G1
        $gate('G1', ($collection['served'] ?? false) === true ? 'pass' : 'fail', ($collection['served'] ?? false) ? 'the host built and the site served' : 'not served: '.($collection['error'] ?? 'unknown'));

        // G2: the first byte, no script.
        $p = [];
        foreach ($routes as $r) {
            $seo = $r['ssr']['seo'] ?? [];
            if (($r['ssr']['status'] ?? 0) !== 200) {
                $p[] = "{$r['route']}: answered ".($r['ssr']['status'] ?? 0);
            }
            if (($seo['h1Count'] ?? 0) < 1) {
                $p[] = "{$r['route']}: no h1 in the first byte";
            }
            if (($seo['hasNav'] ?? false) !== true) {
                $p[] = "{$r['route']}: no nav landmark in the first byte";
            }
        }
        $gate('G2', $routes === [] ? 'not_measured' : $fails($p), $p === [] ? count($routes).' route(s) serve real content without JavaScript' : implode('; ', $p), ['problems' => $p]);

        // G3: every briefed route is a page of the site and answers a direct load.
        $siteRoutes = array_column($site['pages'] ?? [], 'route');
        $status = array_column(array_map(static fn ($r) => ['route' => $r['route'], 's' => $r['ssr']['status'] ?? 0], $routes), 's', 'route');
        $p = [];
        foreach ($briefedRoutes as $route) {
            if (! in_array($route, $siteRoutes, true)) {
                $p[] = "{$route}: not a page of the site";
            } elseif (($status[$route] ?? 0) !== 200) {
                $p[] = "{$route}: a direct load answered ".($status[$route] ?? 'nothing');
            }
        }
        $gate('G3', $routes === [] ? 'not_measured' : $fails($p), $p === [] ? count($briefedRoutes).' briefed route(s), each a real URL' : implode('; ', $p), ['briefed' => $briefedRoutes, 'site' => $siteRoutes]);

        // G4: nav and footer present everywhere and structurally identical.
        $p = [];
        foreach (['nav', 'footer'] as $landmark) {
            $hashes = [];
            foreach ($routes as $r) {
                $html = $r['landmarks'][$landmark] ?? null;
                if ($html === null) {
                    $p[] = "{$r['route']}: no {$landmark}";

                    continue;
                }
                $hashes[hash('sha256', $html)][] = $r['route'];
            }
            if (count($hashes) > 1) {
                $p[] = "{$landmark} differs: ".implode(' vs ', array_map(static fn ($rs) => implode(',', $rs), $hashes));
            }
        }
        $gate('G4', $routes === [] ? 'not_measured' : $fails($p), $p === [] ? 'nav and footer identical on every route' : implode('; ', $p));

        // G5: zero 4xx/5xx in the internal crawl; nav goes to the site's pages.
        $p = [];
        foreach ($measures['site']['links'] ?? [] as $l) {
            if (($l['status'] ?? 0) >= 400 || ($l['status'] ?? 0) === 0) {
                $p[] = "{$l['path']} answered {$l['status']}";
            }
        }
        foreach ($routes as $r) {
            foreach ($r['links'] ?? [] as $l) {
                if (($l['inNav'] ?? false) && $l['path'] !== null && ! in_array($l['path'], $siteRoutes, true)) {
                    $p[] = "nav on {$r['route']} links to {$l['path']}, which is not a page";
                }
            }
        }
        // Zero links crawled because nothing was measured is not "all resolve".
        $gate('G5', $routes === [] || ! isset($measures['site']['links']) ? 'not_measured' : $fails(array_values(array_unique($p))), $p === [] ? count($measures['site']['links'] ?? []).' internal link(s), all resolve' : implode('; ', array_unique($p)));

        // G6, G7 from the inspector.
        $console = [];
        $a11y = [];
        foreach ($inspection['pages'] ?? [] as $page) {
            $c = $page['checks'] ?? [];
            $at = "{$page['route']}@{$page['width']}";
            foreach ([...($c['console']['errors'] ?? []), ...($c['console']['pageErrors'] ?? []), ...($c['render']['hydrationErrors'] ?? [])] as $m) {
                $console[] = "{$at}: {$m}";
            }
            foreach ([...($c['axe']['serious'] ?? []), ...($c['contrast']['violations'] ?? [])] as $v) {
                $a11y[] = "{$at}: {$v['id']} ({$v['count']} node(s))";
            }
        }
        $inspected = ($inspection['pages'] ?? []) !== [];
        $gate('G6', $inspected ? $fails($console) : 'not_measured', $console === [] ? 'no console error, page error or hydration warning' : implode('; ', array_slice($console, 0, 8)), ['errors' => array_slice($console, 0, 40)]);
        $gate('G7', $inspected ? $fails($a11y) : 'not_measured', $a11y === [] ? 'no serious or critical axe violation, contrast included' : implode('; ', array_slice($a11y, 0, 8)), ['violations' => array_slice($a11y, 0, 40)]);

        // G8
        $p = [];
        $measured = 0;
        foreach ($routes as $r) {
            foreach ([320, 375] as $w) {
                $m = $r['reflow'][$w] ?? $r['reflow'][(string) $w] ?? null;
                if (! isset($m['scrollWidth'])) {
                    continue;
                }
                $measured++;
                if ($m['scrollWidth'] > $m['clientWidth']) {
                    $p[] = "{$r['route']}@{$w}: {$m['scrollWidth']} px wide in {$m['clientWidth']}";
                }
            }
        }
        $gate('G8', ($routes === [] || $measured < count($routes) * 2) && $p === [] ? 'not_measured' : $fails($p), $p === [] ? 'no horizontal scroll at 320 or 375' : implode('; ', $p));

        // G9
        if (($measures['validator']['version'] ?? null) === null) {
            $gate('G9', 'not_measured', 'the validator did not load: '.($measures['validator']['error'] ?? 'unknown'));
        } else {
            $p = [];
            $unvalidated = [];
            foreach ($routes as $r) {
                if (! isset($r['validity']['errorCount'])) {
                    $unvalidated[] = $r['route'];

                    continue;
                }
                foreach ($r['validity']['errors'] ?? [] as $e) {
                    $p[] = "{$r['route']}: {$e['rule']} {$e['message']}";
                }
                foreach ($r['duplicate_ids'] ?? [] as $d) {
                    $p[] = "{$r['route']}: duplicate id \"{$d['id']}\" in the hydrated page";
                }
            }
            $status9 = $p !== [] ? 'fail' : ($unvalidated !== [] ? 'not_measured' : 'pass');
            $gate('G9', $status9, $p !== [] ? implode('; ', array_slice($p, 0, 8)) : ($unvalidated ? 'not validated: '.implode(', ', $unvalidated) : 'zero validator errors on every route (html-validate '.$measures['validator']['version'].')'),
                ['errors' => array_slice($p, 0, 40), 'parse_repairs' => array_column($routes, 'parse_repairs', 'route')]);
        }

        // G10
        $p = [];
        $titles = [];
        $descriptions = [];
        foreach ($routes as $r) {
            $seo = $r['ssr']['seo'] ?? [];
            $at = $r['route'];
            if (count($seo['titles'] ?? []) > 1) {
                $p[] = "{$at}: ".count($seo['titles']).' <title> elements in the first byte; a reader takes the first, "'.$seo['titles'][0].'"';
            }
            if (trim((string) ($seo['title'] ?? '')) === '') {
                $p[] = "{$at}: no title";
            } else {
                $titles[$seo['title']][] = $at;
            }
            if (trim((string) ($seo['description'] ?? '')) === '') {
                $p[] = "{$at}: no meta description";
            } else {
                $descriptions[$seo['description']][] = $at;
            }
            if (($seo['h1Count'] ?? 0) !== 1) {
                $p[] = "{$at}: ".($seo['h1Count'] ?? 0).' h1 elements';
            }
            if (trim((string) ($seo['lang'] ?? '')) === '') {
                $p[] = "{$at}: no html lang";
            }
            if (trim((string) ($seo['canonical'] ?? '')) === '') {
                $p[] = "{$at}: no canonical link";
            }
            if (($seo['noindex'] ?? false) === true) {
                $p[] = "{$at}: noindex";
            }
        }
        foreach ([$titles, $descriptions] as $i => $seen) {
            foreach ($seen as $text => $at) {
                if (count($at) > 1) {
                    $p[] = ($i === 0 ? 'title' : 'description').' repeated on '.implode(', ', $at);
                }
            }
        }
        $sitemap = $measures['site']['sitemap'] ?? ['status' => 0, 'paths' => []];
        if (($sitemap['status'] ?? 0) !== 200) {
            $p[] = 'sitemap.xml answered '.($sitemap['status'] ?? 0);
        } else {
            foreach ($siteRoutes as $route) {
                if (! in_array($route, $sitemap['paths'] ?? [], true)) {
                    $p[] = "sitemap.xml does not list {$route}";
                }
            }
        }
        $gate('G10', $routes === [] ? 'not_measured' : $fails($p), $p === [] ? 'unique title and description, one h1, lang, canonical, indexable, all in the sitemap' : implode('; ', array_slice($p, 0, 10)), ['problems' => $p]);

        // G11
        $p = [];
        $unmeasured = [];
        foreach ($routes as $r) {
            $cls = $r['vitals']['cls'] ?? null;
            if ($cls === null) {
                $unmeasured[] = $r['route'];
            } elseif ($cls > self::CLS_MAX) {
                $p[] = "{$r['route']}: CLS {$cls}";
            }
        }
        $gate('G11', $p !== [] ? 'fail' : ($unmeasured !== [] || $routes === [] ? 'not_measured' : 'pass'),
            $p !== [] ? implode('; ', $p) : ($unmeasured ? 'no CLS reading for '.implode(', ', $unmeasured) : 'CLS <= '.self::CLS_MAX.' on every route (median of 3)'),
            ['cls' => array_column(array_map(static fn ($r) => ['r' => $r['route'], 'c' => $r['vitals']['cls'] ?? null], $routes), 'c', 'r')]);

        // G12: only kit node types; no hand-written markup smuggled into props.
        $p = [];
        $docs = [...array_map(static fn ($pg) => ['at' => $pg['route'], 'doc' => $pg['doc']], $site['pages'] ?? [])];
        foreach (['header', 'footer', 'notFound'] as $k) {
            if (isset($site[$k])) {
                $docs[] = ['at' => $k, 'doc' => $site[$k]];
            }
        }
        foreach ($docs as ['at' => $at, 'doc' => $doc]) {
            foreach ($doc['nodes'] ?? [] as $node) {
                if (! in_array($node['type'] ?? '', $nodeTypes, true)) {
                    $p[] = "{$at}: node {$node['id']} is a '{$node['type']}', not a kit primitive";
                }
                array_walk_recursive($node['props'], static function ($v) use (&$p, $at, $node): void {
                    if (is_string($v) && preg_match('/<\s*(button|input|select|textarea|form|div|span|a|img|nav|section)\b/i', $v) === 1) {
                        $p[] = "{$at}: node {$node['id']} carries hand-written markup";
                    }
                });
            }
        }
        $gate('G12', $fails(array_values(array_unique($p))), $p === [] ? 'every node is a kit primitive or island' : implode('; ', array_slice(array_unique($p), 0, 8)));

        return $out;
    }

    /** DONE needs every gate to pass: a fail or a not-measured blocks it. @param list<array{status:string}> $gates */
    public static function allPass(array $gates): bool
    {
        foreach ($gates as $g) {
            if (! in_array($g['status'], ['pass', 'partial'], true)) {
                return false;
            }
        }

        return $gates !== [];
    }
}
