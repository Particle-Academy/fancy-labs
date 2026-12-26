<?php

declare(strict_types=1);

namespace App\Lab\Graph;

/**
 * Judges a `graph` run: what lanes/graph/driver.mjs observed in the browser for
 * every built-in preset, against what fancy-graph's documented contract says
 * must happen.
 *
 * Every expectation comes from outside the code under test: the graph the app
 * renders (lanes/graph/app/data.json, read here, never echoed by the driver),
 * the preset ids and the default light and dark backgrounds the package
 * documents (README: Views, Theme). A check whose answer came from fancy-graph
 * itself would pass whatever it did.
 */
final class GraphChecks
{
    public const STEPS = [
        'candidate-loaded',
        'presets-listed',
        'views-render',
        'type-colours',
        'pick-select',
        'labels-text',
        'step-focus',
        'neighbourhood',
        'camera',
        'preset-shape',
        'theme',
        'no-errors',
    ];

    public const PRESETS = ['2d' => ['clustered', 'hierarchy', 'network', 'radial'], '3d' => ['cosmos', 'layered', 'network']];

    /** The documented default backgrounds (fancy-graph README: Theme). */
    public const BACKGROUND = ['light' => [248, 250, 252], 'dark' => [11, 16, 32]];

    /** The node the driver picks, focuses and steps from, and the node whose label is markup. */
    public const PICKED = 'n4';

    public const MARKUP = 'n7';

    /**
     * How far apart in hue (degrees) two types' colours must be to tell apart.
     * Hue, not RGB distance: 3D shading darkens a colour but keeps its hue. On
     * the recorded runs, distinct types sit 36 degrees or more apart and
     * colliding ones under 1.
     */
    public const HUE_GAP = 12.0;

    /** @return array{nodes: list<array<string,mixed>>, links: list<array<string,mixed>>} */
    public static function data(): array
    {
        return json_decode((string) file_get_contents(base_path('lanes/graph/app/data.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The node's links in input order, each as the node at the other end:
     * fancy-graph's documented stable order for neighbors() and stepFocus.
     *
     * @return list<string>
     */
    public static function neighbours(string $id, ?array $data = null): array
    {
        $out = [];
        foreach (($data ?? self::data())['links'] as $l) {
            if ($l['source'] === $id && $l['target'] !== $id) {
                $out[] = $l['target'];
            } elseif ($l['target'] === $id && $l['source'] !== $id) {
                $out[] = $l['source'];
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $driver  lanes/graph/driver.mjs's result
     * @return array{steps: list<array{index:int, call:string, by:string, pass:bool, problems:list<string>, text:string}>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, ?array $data = null): array
    {
        $data ??= self::data();
        $views = is_array($driver['observations']['views'] ?? null) ? $driver['observations']['views'] : [];
        $steps = [];
        $failures = [];
        foreach (self::STEPS as $index => $call) {
            $problems = self::problems($call, $driver, $views, $data);
            $shown = match ($call) {
                'candidate-loaded' => ['fancy-graph' => $driver['version'] ?? null, 'browser' => $driver['browser'] ?? null],
                'presets-listed' => $driver['presets'] ?? null,
                'no-errors' => ['page' => $driver['page_errors'] ?? null, 'console' => $driver['console_errors'] ?? null],
                default => array_map(static fn (mixed $v): mixed => is_array($v) ? ($v[self::KEY[$call] ?? ''] ?? null) : null, $views),
            };
            $steps[] = ['index' => $index, 'call' => $call, 'by' => 'browser', 'pass' => $problems === [], 'problems' => $problems,
                'text' => json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''];
            foreach ($problems as $p) {
                $failures[] = ['check' => $call, 'step' => $index, 'detail' => $p];
            }
        }
        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** Which observation each per-view step shows. */
    private const KEY = ['views-render' => 'mounted', 'type-colours' => 'colours', 'pick-select' => 'pick', 'labels-text' => 'labels', 'step-focus' => 'step',
        'neighbourhood' => 'neighbourhood', 'camera' => 'camera', 'preset-shape' => 'shape', 'theme' => 'theme'];

    /** @return list<string> */
    private static function problems(string $call, array $driver, array $views, array $data): array
    {
        if ($call === 'candidate-loaded') {
            return (string) ($driver['version'] ?? '') === '' ? ['the run did not record the fancy-graph version it loaded'] : [];
        }
        if ($call === 'presets-listed') {
            $problems = [];
            foreach (self::PRESETS as $kind => $want) {
                $got = array_map('strval', (array) ($driver['presets'][$kind] ?? []));
                sort($got);
                if ($got !== $want) {
                    $problems[] = "the {$kind} presets must be exactly ".implode(', ', $want).'; the package lists '.json_encode($got);
                }
            }

            return $problems;
        }
        if ($call === 'no-errors') {
            // No error is evidence only from a page that loaded: the app listed its presets.
            $problems = is_array($driver['presets'] ?? null) ? [] : ['the page never loaded, so the absence of errors shows nothing'];
            foreach (['page_errors' => 'page error', 'console_errors' => 'console error'] as $key => $what) {
                foreach ((array) ($driver[$key] ?? []) as $e) {
                    $problems[] = "a {$what}: {$e}";
                }
            }

            return $problems;
        }

        $problems = [];
        foreach (self::PRESETS as $kind => $presets) {
            foreach ($presets as $preset) {
                $key = "{$kind}:{$preset}";
                $v = $views[$key] ?? null;
                if (! is_array($v)) {
                    $problems[] = "{$key}: never observed";

                    continue;
                }
                if (isset($v['error'])) {
                    $problems[] = "{$key}: the driver could not drive it: {$v['error']}";

                    continue;
                }
                foreach (self::per($call, $kind, $preset, $v, $data) as $p) {
                    $problems[] = "{$key}: {$p}";
                }
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function per(string $call, string $kind, string $preset, array $v, array $data): array
    {
        $nodes = count($data['nodes']);
        $links = count($data['links']);
        $first = $kind === '3d' ? 'dark' : 'light';
        $second = $kind === '3d' ? 'light' : 'dark';

        return match ($call) {
            'views-render' => self::render($kind, $preset, (array) ($v['mounted'] ?? []), $nodes, $links, $first),
            'type-colours' => self::colours((array) ($v['colours'] ?? []), $data),
            'pick-select' => self::pick((array) ($v['pick'] ?? [])),
            'labels-text' => self::labels((array) ($v['labels'] ?? []), $data),
            'step-focus' => self::step((array) ($v['step'] ?? []), $data),
            'neighbourhood' => self::neighbourhood((array) ($v['neighbourhood'] ?? []), $data),
            'camera' => self::camera($kind, (array) ($v['camera'] ?? [])),
            'preset-shape' => self::shape($kind, $preset, (array) ($v['shape'] ?? []), $data),
            'theme' => self::theme((array) ($v['theme'] ?? []), $first, $second),
            default => ["no check for {$call}"],
        };
    }

    /** @return list<string> */
    private static function render(string $kind, string $preset, array $m, int $nodes, int $links, string $theme): array
    {
        $a = (array) ($m['attrs'] ?? []);
        $problems = [];
        if (($a['renderer'] ?? null) !== $kind || ($a['preset'] ?? null) !== $preset) {
            $problems[] = "the root must say renderer {$kind}, preset {$preset}; it says ".json_encode([$a['renderer'] ?? null, $a['preset'] ?? null]);
        }
        if ((string) ($a['nodes'] ?? '') !== (string) $nodes || (string) ($a['links'] ?? '') !== (string) $links) {
            $problems[] = "the root must count {$nodes} nodes and {$links} links (data.json); it counts ".json_encode([$a['nodes'] ?? null, $a['links'] ?? null]);
        }
        if (($a['theme'] ?? null) !== $theme) {
            $problems[] = "asked for the {$theme} theme; the root says ".json_encode($a['theme'] ?? null);
        }
        $p = (array) ($m['pixels'] ?? []);
        if (! self::near($p['corner'] ?? null, self::BACKGROUND[$theme])) {
            $problems[] = "the background must be the {$theme} theme's (".implode(',', self::BACKGROUND[$theme]).'); the corner pixel is '.json_encode($p['corner'] ?? null);
        }
        if (($p['drawn'] ?? 0) < 0.002 * max(1, (int) ($p['total'] ?? 0))) {
            $problems[] = 'the view drew nothing over its background: '.json_encode($p);
        }

        return $problems;
    }

    /**
     * Per-type colours (owner, 2026-11-26) must tell the types apart: each
     * type's most common painted colour, read at its nodes' centres, is its
     * own, at least HUE_GAP degrees of hue from every other type's.
     *
     * @return list<string>
     */
    private static function colours(array $c, array $data): array
    {
        $types = array_values(array_unique(array_column($data['nodes'], 'group')));
        $problems = [];
        foreach ($types as $t) {
            if (! is_array($c[$t]['rgb'] ?? null) || (int) ($c[$t]['votes'] ?? 0) < 2) {
                $problems[] = "the {$t} nodes were not sampled on the canvas: ".json_encode($c[$t] ?? null);
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        foreach ($types as $i => $a) {
            foreach (array_slice($types, $i + 1) as $b) {
                $d = abs(self::hue($c[$a]['rgb']) - self::hue($c[$b]['rgb']));
                $d = round(min($d, 360 - $d), 1);
                if ($d < self::HUE_GAP) {
                    $problems[] = "the {$a} and {$b} types are painted alike (".json_encode($c[$a]['rgb']).' and '.json_encode($c[$b]['rgb']).": {$d} degrees of hue apart, under ".self::HUE_GAP.')';
                }
            }
        }

        return $problems;
    }

    /** @param  array{0:int|float, 1:int|float, 2:int|float}  $rgb  0..255 */
    public static function hue(array $rgb): float
    {
        [$r, $g, $b] = [$rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255];
        $max = max($r, $g, $b);
        $d = $max - min($r, $g, $b);
        if ($d == 0) {
            return 0.0;
        }
        $h = match (true) {
            $max == $r => fmod(($g - $b) / $d, 6),
            $max == $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        } * 60;

        return $h < 0 ? $h + 360 : $h;
    }

    /** @return list<string> */
    private static function pick(array $p): array
    {
        if (! is_array($p['at'] ?? null)) {
            return ['the picked node '.self::PICKED.' has no screen position: it is not in view'];
        }
        $problems = [];
        if (($p['selected'] ?? null) !== self::PICKED) {
            $problems[] = 'a real click on '.self::PICKED.' must select it; the root says '.json_encode($p['selected'] ?? null);
        }
        $user = array_filter((array) ($p['selections'] ?? []), static fn (mixed $s): bool => is_array($s) && ($s['id'] ?? null) === self::PICKED && ($s['source'] ?? null) === 'user');
        if ($user === []) {
            $problems[] = 'onSelectedChange must report the click as '.self::PICKED.' from the user; it reported '.json_encode($p['selections'] ?? null);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function labels(array $l, array $data): array
    {
        $want = collect($data['nodes'])->firstWhere('id', self::MARKUP)['label'];
        $shown = collect((array) ($l['shown'] ?? []))->firstWhere('id', self::MARKUP);
        $problems = [];
        if (($shown['text'] ?? null) !== $want) {
            $problems[] = 'the selected node '.self::MARKUP."'s label must read exactly ".json_encode($want, JSON_UNESCAPED_UNICODE).', as text; it reads '.json_encode($shown['text'] ?? null, JSON_UNESCAPED_UNICODE);
        }
        if (($l['markup_elements'] ?? null) !== 0) {
            $problems[] = 'a label must never become markup: found '.json_encode($l['markup_elements'] ?? null).' element(s) in the label layer';
        }

        return $problems;
    }

    /** @return list<string> */
    private static function step(array $s, array $data): array
    {
        $order = self::neighbours(self::PICKED, $data);
        $problems = [];
        $ids = $s['neighbors'] ?? null;
        $links = $s['neighbor_links'] ?? (self::stringList($ids)
            ? array_map(static fn (string $id): array => ['id' => $id, 'synthetic' => false], $ids) : null);
        $real = [];
        $observed = [];
        $synthetic = false;
        if (! is_array($links) || ! array_is_list($links)) {
            $problems[] = 'neighbors('.self::PICKED.') observations are malformed';
        } else {
            foreach ($links as $link) {
                if (! is_array($link) || ! is_string($link['id'] ?? null) || ! is_bool($link['synthetic'] ?? null)) {
                    $problems[] = 'a neighbor id or synthetic flag observation is malformed';

                    continue;
                }
                $observed[] = $link['id'];
                if ($link['synthetic']) {
                    $synthetic = true;
                    if (! str_starts_with($link['id'], 'cosmos:galaxy:')) {
                        $problems[] = 'only a synthetic galaxy core may follow the input neighbors';
                    }
                } else {
                    if ($synthetic) {
                        $problems[] = 'real input neighbors must come before marked synthetic cores';
                    }
                    $real[] = $link['id'];
                }
            }
        }
        if ($real !== $order || $observed !== $ids) {
            $problems[] = 'neighbors('.self::PICKED.') must list its real input links in input order: '.json_encode($order).'; got '.json_encode($ids);
        }
        if (($s['next'] ?? null) !== ($order[0] ?? null)) {
            $problems[] = "stepFocus('next') from ".self::PICKED.' must reach its first link, '.json_encode($order[0] ?? null).'; it reached '.json_encode($s['next'] ?? null);
        }
        $back = $order[count($order) - 1] ?? null;
        if (($s['previous_back'] ?? null) !== $back) {
            $problems[] = "stepFocus('previous') then wraps to the last link, ".json_encode($back).'; it reached '.json_encode($s['previous_back'] ?? null);
        }
        if (($s['focused_attr'] ?? null) !== ($s['previous_back'] ?? false)) {
            $problems[] = 'data-fancy-graph-focused must follow the step: '.json_encode($s['focused_attr'] ?? null);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function neighbourhood(array $n, array $data): array
    {
        $allowed = [self::PICKED, ...self::neighbours(self::PICKED, $data)];
        $labels = array_map('strval', (array) ($n['labels'] ?? []));
        $problems = [];
        if (($n['focused_attr'] ?? null) !== self::PICKED) {
            $problems[] = 'the focused prop must reach the root: '.json_encode($n['focused_attr'] ?? null);
        }
        if (! in_array(self::PICKED, $labels, true)) {
            $problems[] = 'the focused node must always be labelled; labels were '.json_encode($labels);
        }
        $extra = array_values(array_diff($labels, $allowed));
        if ($extra !== []) {
            $problems[] = 'in neighbourhood mode only the focus and its neighbours may be labelled; also labelled '.json_encode($extra);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function camera(string $kind, array $c): array
    {
        $problems = [];
        if ($kind === '2d') {
            if (($c['orbit_returned'] ?? null) !== false) {
                $problems[] = 'orbit() has no meaning in 2D and must return false; it returned '.json_encode($c['orbit_returned'] ?? null);
            }
            $z1 = (float) ($c['after_orbit']['zoom'] ?? 0);
            $z2 = (float) ($c['after_zoom']['zoom'] ?? 0);
            if ($z1 <= 0 || abs($z2 / $z1 - 2) > 0.04) {
                $problems[] = "zoom(2) must double the zoom; it went from {$z1} to {$z2}";
            }

            return $problems;
        }
        if (($c['orbit_returned'] ?? null) !== true) {
            $problems[] = 'orbit() must rotate the 3D camera and return true; it returned '.json_encode($c['orbit_returned'] ?? null);
        }
        $dy = fmod((float) ($c['after_orbit']['yaw'] ?? 0) - (float) ($c['before']['yaw'] ?? 0) + 3 * M_PI, 2 * M_PI) - M_PI;
        if (abs($dy - 0.3) > 0.03) {
            $problems[] = 'orbit(0.3, 0) must turn the camera 0.3 rad about the target; it turned '.round($dy, 3);
        }
        $d1 = (float) ($c['after_orbit']['distance'] ?? 0);
        $d2 = (float) ($c['after_zoom']['distance'] ?? 0);
        if ($d1 <= 0 || abs($d2 / $d1 - 0.5) > 0.03) {
            $problems[] = "zoom(2) must halve the camera distance; it went from {$d1} to {$d2}";
        }

        return $problems;
    }

    /** @return list<string> */
    private static function shape(string $kind, string $preset, array $s, array $data): array
    {
        $pos = (array) ($s['positions'] ?? []);
        $groups = array_values(array_unique(array_column($data['nodes'], 'group')));
        sort($groups);
        $clusterIds = array_map(static fn (mixed $c): string => (string) ($c['id'] ?? ''), (array) ($s['clusters'] ?? []));
        $sortedIds = $clusterIds;
        sort($sortedIds);
        $y = static fn (string $id): ?float => isset($pos[$id][1]) ? (float) $pos[$id][1] : null;
        foreach ($data['nodes'] as $n) {
            $p = $pos[$n['id']] ?? null;
            if (! is_array($p) || count(array_filter($p, 'is_numeric')) !== 3) {
                return ["{$n['id']} has no finite position"];
            }
        }

        return match ("{$kind}:{$preset}") {
            '2d:network' => count(array_unique(array_map(static fn (array $p): string => round($p[0]).','.round($p[1]), $pos))) > count($pos) / 2 ? [] : ['a force network must spread its nodes; most share a spot'],
            '3d:network' => array_filter($pos, static fn (array $p): bool => abs((float) $p[2]) > 1) !== [] ? [] : ['a 3D network must use depth; every node has z = 0'],
            '2d:radial' => self::origin($s['centred_on_selection'] ?? null) ? [] : ['the radial view must centre the selected node n4 at the origin; it is at '.json_encode($s['centred_on_selection'] ?? null)],
            '2d:hierarchy' => ($y('n0') < $y('n1') && $y('n1') < $y('n4') && $y('n4') < $y('n13')) ? [] : ['the hierarchy must put each parent above its child (n0, n1, n4, n13 by data.json): y = '.json_encode([$y('n0'), $y('n1'), $y('n4'), $y('n13')])],
            '2d:clustered' => $sortedIds === $groups ? [] : ['one cluster per node type '.json_encode($groups).'; got '.json_encode($clusterIds)],
            '3d:cosmos' => self::cosmos($s, $data),
            '3d:layered' => self::layers($sortedIds, $groups, $data, $y),
            default => ["no shape check for {$kind}:{$preset}"],
        };
    }

    /** Grouped galaxies by default, with an explicit off switch (fancy-graph 0.5). */
    private static function cosmos(array $shape, array $data): array
    {
        $problems = [];
        $observed = $shape['cosmos'] ?? null;
        if (! is_array($observed)) {
            return [...$problems, 'cosmos default and configured lenses were never observed'];
        }
        $default = (array) ($observed['default'] ?? []);
        $ids = $default['node_ids'] ?? null;
        $validIds = self::stringList($ids);
        $ids = $validIds ? $ids : [];
        if (! $validIds || count(array_unique($ids)) !== count($ids)
            || array_diff(array_column($data['nodes'], 'id'), $ids) !== []) {
            $problems[] = 'the default cosmos must retain the input as real nodes';
        }

        $problems = [...$problems, ...self::defaultGalaxies($shape, $default, $data, $ids)];
        if (($observed['disabled']['clusters'] ?? null) !== []) {
            $problems[] = 'cosmos galaxies: false must be observed with no galaxy clusters';
        }
        $systems = $default['systems'] ?? null;
        if (! is_array($systems) || $systems === []) {
            $problems[] = 'the default cosmos did not expose any system-centre nodes';
        } else {
            foreach ($systems as $system) {
                if (! is_array($system)) {
                    $problems[] = 'a system-centre node observation is malformed';

                    continue;
                }
                $id = $system['id'] ?? null;
                if (! is_string($id) || ! in_array($id, $ids, true)
                    || ! is_bool($system['synthetic'] ?? null)
                    || ! self::finitePosition($system['position'] ?? null)) {
                    $problems[] = 'every real or synthetic system centre must resolve as a node with a finite position';
                }
            }
        }

        $groups = [];
        foreach ($data['nodes'] as $node) {
            $groups[$node['group']][] = $node['id'];
        }
        ksort($groups);
        $clusters = $observed['galaxies']['clusters'] ?? null;
        $clusters = is_array($clusters) && array_is_list($clusters) ? $clusters : [];
        $got = [];
        foreach ($clusters as $cluster) {
            if (is_array($cluster) && is_string($cluster['id'] ?? null)) {
                $got[] = $cluster['id'];
            }
        }
        sort($got);
        if ($got !== array_keys($groups)) {
            $problems[] = 'explicit galaxies by type must expose one galaxy per input type';
        }
        foreach ($clusters as $cluster) {
            if (! is_array($cluster) || ! is_string($cluster['id'] ?? null) || ! self::stringList($cluster['members'] ?? null)) {
                $problems[] = 'explicit galaxy id or members observation is malformed';

                continue;
            }
            $type = $cluster['id'];
            $members = array_values(array_intersect($cluster['members'], array_column($data['nodes'], 'id')));
            sort($members);
            $want = $groups[$type] ?? [];
            sort($want);
            if ($members !== $want) {
                $problems[] = 'explicit galaxy '.$type.' must retain exactly its input members';
            }
        }
        $configured = (array) ($observed['configured'] ?? []);
        $constellations = $configured['constellations'] ?? null;
        $constellations = is_array($constellations) && array_is_list($constellations) ? $constellations : [];
        $project = count($constellations) === 1 ? $constellations[0] : [];
        $members = (array) ($project['members'] ?? []);
        sort($members);
        $want = $groups['project'] ?? [];
        sort($want);
        if (($project['id'] ?? null) !== 'projects' || ($project['label'] ?? null) !== 'Projects'
            || $members !== $want || ($configured['constellation_selected'] ?? null) !== true
            || ($configured['labels'] ?? null) !== ['Projects']) {
            $problems[] = 'configured constellations must expose and select Projects with exactly the project nodes';
        }
        $comets = $configured['comets'] ?? null;
        $comets = is_array($comets) && array_is_list($comets) ? $comets : [];
        $comet = count($comets) === 1 ? $comets[0] : [];
        if (($comet['id'] ?? null) !== 'n39'
            || ! is_numeric($comet['tail'] ?? null) || ! is_finite((float) $comet['tail']) || $comet['tail'] <= 0
            || ! self::finitePosition($comet['position'] ?? null)) {
            $problems[] = 'configured recency comets must expose the recent n39 as a positioned comet with a tail';
        }
        foreach (['comets', 'constellations'] as $layer) {
            if (! is_int($configured['paint'][$layer] ?? null) || $configured['paint'][$layer] <= 0
                || ($configured['paint_stable'][$layer] ?? null) !== 0) {
                $problems[] = 'configured '.$layer.' must change the canvas pixels when its visible layer is toggled';
            }
        }

        return $problems;
    }

    /** Synthetic cores and gravity must remain distinct from the authored input. */
    private static function defaultGalaxies(array $shape, array $default, array $data, array $ids): array
    {
        $groups = [];
        foreach ($data['nodes'] as $node) {
            $groups[$node['group']][] = $node['id'];
        }
        ksort($groups);
        $problems = [];
        $clusters = $default['clusters'] ?? null;
        $clusters = is_array($clusters) && array_is_list($clusters) ? $clusters : [];
        $cores = $default['cores'] ?? null;
        $cores = is_array($cores) && array_is_list($cores) ? $cores : [];
        $byType = [];
        $coreIds = [];
        foreach ($cores as $core) {
            if (! is_array($core) || ! is_string($core['id'] ?? null)
                || ! is_string($core['galaxy'] ?? null) || ! isset($groups[$core['galaxy']])
                || isset($byType[$core['galaxy']]) || ($core['synthetic'] ?? null) !== true
                || ! self::finitePosition($core['position'] ?? null)) {
                $problems[] = 'each default galaxy needs its own marked synthetic core with a finite position';

                continue;
            }
            $byType[$core['galaxy']] = $core['id'];
            $coreIds[] = $core['id'];
        }
        $types = array_keys($byType);
        sort($types);
        $wantIds = [...array_column($data['nodes'], 'id'), ...$coreIds];
        sort($wantIds);
        $actualIds = $ids;
        sort($actualIds);
        if ($types !== array_keys($groups) || count(array_unique($coreIds)) !== count($groups)
            || $actualIds !== $wantIds) {
            $problems[] = 'default galaxies must add exactly one synthetic core per type and retain every input node';
        }
        $clusterTypes = [];
        $summary = [];
        foreach ($clusters as $cluster) {
            if (! is_array($cluster) || ! is_string($cluster['id'] ?? null)
                || ! self::stringList($cluster['members'] ?? null)) {
                $problems[] = 'default galaxy members observation is malformed';

                continue;
            }
            $type = $cluster['id'];
            $clusterTypes[] = $type;
            $members = $cluster['members'];
            $want = [...($groups[$type] ?? []), ...(isset($byType[$type]) ? [$byType[$type]] : [])];
            sort($members);
            sort($want);
            if ($members !== $want) {
                $problems[] = 'default galaxy '.$type.' must retain exactly its input members and its core';
            }
            $summary[] = ['id' => $type, 'members' => count($cluster['members'])];
        }
        sort($clusterTypes);
        if ($clusterTypes !== array_keys($groups) || ($shape['clusters'] ?? null) !== $summary) {
            $problems[] = 'grouped data forms galaxies by default: one cluster per input type';
        }
        $counts = ['nodes' => count($data['nodes']), 'links' => count($data['links']),
            'synthetic_nodes' => count($groups), 'synthetic_links' => count($data['nodes'])];
        if (($default['counts'] ?? null) !== $counts || ($default['root_counts'] ?? null) !== $counts) {
            $problems[] = 'input node/link counts and synthetic node/link counts must be reported separately';
        }
        $links = $default['links'] ?? null;
        $links = is_array($links) && array_is_list($links) ? $links : [];
        $realLinks = [];
        $extra = [];
        $gravity = $default['gravity'] ?? null;
        $validGravity = is_array($gravity) && array_is_list($gravity) && count($gravity) === count($links);
        $classified = $validGravity;
        foreach ($links as $index => $link) {
            $made = is_array($link) && ($link['synthetic'] ?? null) === true;
            if ($made) {
                $extra[] = $link;
            } else {
                $realLinks[] = $link;
            }
            // Public preparation may prepend gravity links. Real input edges
            // may themselves become system gravity; neither changes their identity.
            if (! $validGravity || ($made ? ($gravity[$index] ?? null) !== 2 : ! in_array($gravity[$index] ?? null, [0, 1], true))) {
                $classified = false;
            }
        }
        $expected = [];
        foreach ($groups as $type => $members) {
            foreach ($members as $id) {
                $expected[] = ['source' => $id, 'target' => $byType[$type] ?? null, 'kind' => 'cosmos:galaxy', 'synthetic' => true];
            }
        }
        if ($realLinks !== $data['links'] || $extra !== $expected || ! $classified) {
            $problems[] = 'real input links must retain input order, with synthetic galaxy gravity links marked and classified separately';
        }
        $search = $default['search_matches'] ?? null;
        if (! is_array($search) || ($search['n4'] ?? null) !== ['n4']) {
            $problems[] = 'default cosmos search must still find the real node n4';
        }
        foreach (array_keys($groups) as $type) {
            if (($search[$type] ?? null) !== []) {
                $problems[] = 'synthetic cores must be excluded from search for '.$type;
            }
        }

        return $problems;
    }

    private static function finitePosition(mixed $position): bool
    {
        return is_array($position) && count($position) === 3
            && count(array_filter($position, static fn (mixed $v): bool => (is_int($v) || is_float($v)) && is_finite((float) $v))) === 3;
    }

    private static function stringList(mixed $values): bool
    {
        return is_array($values) && array_is_list($values)
            && count(array_filter($values, 'is_string')) === count($values);
    }

    /** @return list<string> */
    private static function layers(array $sortedIds, array $groups, array $data, callable $y): array
    {
        if ($sortedIds !== $groups) {
            return ['one layer per node type '.json_encode($groups).'; got '.json_encode($sortedIds)];
        }
        $problems = [];
        $byGroup = [];
        foreach ($data['nodes'] as $n) {
            $byGroup[$n['group']][] = round((float) $y($n['id']), 3);
        }
        foreach ($byGroup as $g => $ys) {
            if (count(array_unique($ys)) !== 1) {
                $problems[] = "the {$g} layer must be one plane; its nodes sit at y = ".json_encode(array_values(array_unique($ys)));
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function theme(array $t, string $first, string $second): array
    {
        $problems = [];
        if (($t['second_attrs']['theme'] ?? null) !== $second) {
            $problems[] = "asked for the {$second} theme; the root says ".json_encode($t['second_attrs']['theme'] ?? null);
        }
        if (! self::near($t['second_pixels']['corner'] ?? null, self::BACKGROUND[$second])) {
            $problems[] = "the {$second} background must be ".implode(',', self::BACKGROUND[$second]).'; the corner pixel is '.json_encode($t['second_pixels']['corner'] ?? null);
        }

        return $problems;
    }

    private static function near(mixed $rgb, array $want, int $tolerance = 14): bool
    {
        return is_array($rgb) && count($rgb) >= 3 && abs($rgb[0] - $want[0]) <= $tolerance && abs($rgb[1] - $want[1]) <= $tolerance && abs($rgb[2] - $want[2]) <= $tolerance;
    }

    private static function origin(mixed $p): bool
    {
        return is_array($p) && count($p) === 3 && abs((float) $p[0]) < 1e-6 && abs((float) $p[1]) < 1e-6 && abs((float) $p[2]) < 1e-6;
    }
}
