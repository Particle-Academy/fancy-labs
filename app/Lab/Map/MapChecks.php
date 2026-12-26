<?php

declare(strict_types=1);

namespace App\Lab\Map;

use ErrorException;
use Throwable;

/**
 * What the `map` benchmark's consumer must have shown (lanes/map/app).
 *
 * Every expectation is from fancy-map's own guide or worked out by hand from the
 * Web Mercator grid, never read back from the package. At zoom 4 the world is
 * 256 * 2^4 = 4096 px wide, so 11.25 degrees of longitude is 128 px, and the
 * tile edge at 11.178401873711785 degrees north is 128 px above the equator.
 * The map box is 800 x 480 px, so its centre is (400, 240).
 */
final class MapChecks
{
    private const NORTH_128 = 11.178401873711785;

    private const BLUE = [37, 99, 235];

    private const WHITE = [255, 255, 255];

    /** @return array{steps:list<array<string,mixed>>, failures:list<array<string,mixed>>} */
    public static function evaluate(array $driver): array
    {
        $steps = [];
        $failures = [];
        foreach (self::checks() as $name => [$expected, $check]) {
            // A missing observation must fail, never be read as null and so as 0.
            set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message));
            try {
                $pass = $check(is_array($driver['observations'] ?? null) ? $driver['observations'] : [], $driver);
            } catch (Throwable) {
                $pass = false; // an observation is missing or has another shape
            } finally {
                restore_error_handler();
            }
            $steps[] = ['index' => count($steps), 'call' => $name, 'by' => 'browser', 'check' => $name, 'pass' => $pass, 'problems' => $pass ? [] : [$expected]];
            if (! $pass) {
                $failures[] = ['check' => $name, 'step' => null, 'detail' => $expected];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::checks());
    }

    /** @return array<string, array{0:string, 1:callable(array<string,mixed>, array<string,mixed>):bool}> */
    private static function checks(): array
    {
        return [
            'executed' => ['A fancy-map function must have run in the browser, and every script that ran must be mapped to its source.',
                static fn (array $o, array $d): bool => is_string($d['version']) && $d['version'] !== '' && in_array(MapPackages::NAME, $d['coverage']['packages'], true) && $d['coverage']['unmapped'] === []],
            'surface' => ['One map region, marked data-fancy-map="leaflet", carrying the consumer\'s label and the tile source\'s credit.',
                static fn (array $o): bool => [$o['first']['maps'], $o['first']['engine'], $o['first']['role'], $o['first']['name'], $o['first']['attribution']] === [1, 'leaflet', 'region', 'Lab island map', true]],
            'tiles' => ['An 800 x 480 map of zoom 4 centred on 0,0 asks the configured tile source for tiles x 6-9, y 7-8 and nothing else, and lays each 256 px tile on its own place.',
                static fn (array $o): bool => self::tiles($o['first'])],
            'markers' => ['Each marker has one pin with its id as data-map-marker-id, its icon and its label, standing on its own position.',
                static fn (array $o): bool => self::pins($o['first']['pins'], ['harbour' => [400, 240], 'mill' => [272, 240], 'quarry' => [528, 112], 'lighthouse' => [656, 240]])
                    && array_column($o['first']['pins'], 'text', 'id') == ['harbour' => 'H', 'mill' => 'M', 'quarry' => 'Q', 'lighthouse' => 'L']
                    && array_column($o['first']['pins'], 'title', 'id') == ['harbour' => 'Old Harbour', 'mill' => 'Red Mill', 'quarry' => 'Grey Quarry', 'lighthouse' => 'Far Lighthouse']],

            'theme-default' => ['With no token set a pin is #2563eb with a white border and icon, and the selected pin has a #2563eb ring.',
                static fn (array $o): bool => self::painted($o['theme']['seen']['plain'], self::BLUE, self::WHITE, self::BLUE)
                    && self::painted($o['theme']['seen']['plain_again'], self::BLUE, self::WHITE, self::BLUE)],
            'theme-palette' => ['Pins follow the site\'s --fancy-p-info-600 and the ring its --fancy-focus, light and dark.',
                static fn (array $o): bool => self::painted($o['theme']['seen']['site_light'], [11, 110, 79], self::WHITE, [180, 83, 9])
                    && self::painted($o['theme']['seen']['site_dark'], [127, 209, 185], self::WHITE, [251, 191, 36])],
            'theme-pin-tokens' => ['--fancy-map-pin, --fancy-map-pin-on and --fancy-map-pin-selected win over the palette, light and dark.',
                static fn (array $o): bool => self::painted($o['theme']['seen']['own_light'], [138, 28, 124], [254, 240, 138], [20, 83, 45])
                    && self::painted($o['theme']['seen']['own_dark'], [240, 171, 252], [30, 27, 75], [134, 239, 172])],
            'theme-own-colour' => ['A marker\'s own colour wins over every token.',
                static fn (array $o): bool => count($o['theme']['seen']) === 6
                    && array_unique(array_map(static fn (array $pins): string => json_encode(array_slice(self::pin($pins, 'quarry')['fill'], 0, 3)), array_values($o['theme']['seen']))) === ['[185,28,28]']],
            'theme-live' => ['Switching the theme repaints the same pins, with no marker update and nothing reported to the consumer.',
                static fn (array $o): bool => $o['theme']['same_elements'] === true && $o['theme']['told'] === 0],

            'view-pan' => ['Dragging the map 128 px left and 128 px down reports a camera at 11.1784 N, 11.25 E, moves every pin by the same, and is not a click.',
                static fn (array $o): bool => self::camera($o['pan']['panned'], self::NORTH_128, 11.25, 4)
                    && self::pins($o['pan']['panned']['pins'], ['harbour' => [272, 368], 'mill' => [144, 368], 'quarry' => [400, 240], 'lighthouse' => [528, 368]])
                    && self::events($o['pan']['panned'], 'view') !== [] && self::events($o['pan']['panned'], 'click') === []],
            'view-return' => ['After a drag the consumer can set the camera back to where it was.',
                static fn (array $o): bool => self::camera($o['pan']['back'], 0, 0, 4) && self::pins($o['pan']['back']['pins'], self::home())],
            'view-zoom' => ['The map\'s own zoom button reports zoom 5 on the same centre, and the distance between pins doubles.',
                static fn (array $o): bool => self::camera($o['zoom'], 0, 0, 5) && self::over($o['zoom']['pins'], 'harbour', 400, 240) && self::over($o['zoom']['pins'], 'mill', 144, 240)
                    && self::events($o['zoom'], 'view') !== []],
            'view-set' => ['The map follows a camera the consumer sets, a new centre and then a new zoom.',
                static fn (array $o): bool => self::camera($o['steer']['moved'], 0, 22.5, 4) && self::over($o['steer']['moved']['pins'], 'lighthouse', 400, 240)
                    && self::camera($o['steer']['zoomed'], 0, 0, 5) && self::over($o['steer']['zoomed']['pins'], 'mill', 144, 240)],
            'view-set-any-time' => ['A camera, a fit or a followed position that arrives while the map is still zooming is where the map ends up (docs/Map.md: "set view at any time and the map follows").',
                static fn (array $o): bool => array_column($o['interrupt'], 'gliding') === [true, true, true]
                    && self::camera($o['interrupt']['view'], 0, 22.5, 4) && self::over($o['interrupt']['view']['pins'], 'lighthouse', 400, 240)
                    && self::camera($o['interrupt']['fit'], 0, 22.5, 4) && self::over($o['interrupt']['fit']['pins'], 'lighthouse', 400, 240)
                    && self::camera($o['interrupt']['follow'], 0, 5.625, 5) && self::over($o['interrupt']['follow']['pins'], 'harbour', 400, 240)],

            'select' => ['Clicking a pin reports its id with the whole marker, once, is not a map click, and rings that pin only.',
                static fn (array $o): bool => self::events($o['select']['clicked'], 'select') == [['id' => 'mill', 'marker' => ['id' => 'mill', 'position' => ['lat' => 0, 'lng' => -11.25],
                    'label' => 'Red Mill', 'icon' => 'M', 'data' => ['floors' => 3, 'open' => true]]]]
                    && self::events($o['select']['clicked'], 'click') === [] && self::ringed($o['select']['clicked']) === ['mill']],
            'select-set' => ['The consumer can move the selection, it survives a redraw of the pin, and null clears it.',
                static fn (array $o): bool => self::ringed($o['select']['chosen']) === ['lighthouse'] && self::ringed($o['select']['redrawn']) === ['lighthouse']
                    && self::pin($o['select']['redrawn']['pins'], 'lighthouse')['text'] === 'Z'
                    && self::ringed($o['select']['cleared']) === [] && count($o['select']['cleared']['pins']) === 4],
            'map-click' => ['Clicking the background 128 px right of the centre reports 0, 11.25 once and selects nothing.',
                static fn (array $o): bool => count($clicks = self::events($o['click'], 'click')) === 1 && self::point($clicks[0], 0, 11.25) && self::events($o['click'], 'select') === []],
            'marker-drag' => ['A marker made draggable and dragged 64 px right reports 5.625 degrees east of where it was, once, and stays there; the map does not move.',
                static fn (array $o): bool => count($drags = self::events($o['drag'], 'drag')) === 1 && $drags[0]['id'] === 'mill' && self::point($drags[0]['position'], 0, -5.625)
                    && self::camera($o['drag'], 0, 0, 4) && self::pins($o['drag']['pins'], ['mill' => [336, 240]] + self::home())],
            'marker-update' => ['A new marker list moves, recolours, redraws, removes and adds exactly the pins it names, and leaves the camera alone.',
                static fn (array $o): bool => self::pins($o['update']['pins'], ['harbour' => [144, 240], 'mill' => [272, 240], 'lighthouse' => [656, 240], 'orchard' => [528, 240]])
                    && array_slice(self::pin($o['update']['pins'], 'mill')['fill'], 0, 3) === [15, 118, 110] && self::pin($o['update']['pins'], 'lighthouse')['text'] === '7'
                    && self::camera($o['update'], 0, 0, 4)],
            'label' => ['Hovering a pin shows its label.',
                static fn (array $o): bool => $o['label']['first']['tooltip'] === ['Red Mill']],
            'label-update' => ['After the consumer changes a marker\'s label, hovering shows the new label and the pin\'s title is the new label.',
                static fn (array $o): bool => $o['label']['changed']['tooltip'] === ['Blue Mill'] && self::pin($o['label']['changed']['pins'], 'mill')['title'] === 'Blue Mill'],

            'follow' => ['With follow set, every new position of that marker recentres the map on it and is reported, also when positions arrive faster than the camera glides.',
                static fn (array $o): bool => count($o['follow']) === 3 && self::camera($o['follow'][0], 0, 5.625, 4) && self::pins($o['follow'][0]['pins'], ['harbour' => [400, 240], 'mill' => [208, 240], 'quarry' => [464, 112], 'lighthouse' => [592, 240]])
                    && self::camera($o['follow'][1], 0, 11.25, 4) && self::pins($o['follow'][1]['pins'], ['harbour' => [400, 240], 'mill' => [144, 240], 'quarry' => [400, 112], 'lighthouse' => [528, 240]])
                    && self::camera($o['follow'][2], 0, 22.5, 4) && self::pins($o['follow'][2]['pins'], ['harbour' => [400, 240], 'mill' => [16, 240], 'quarry' => [272, 112], 'lighthouse' => [400, 240]])],
            'position' => ['useGeolocationTrack gives the browser\'s position and accuracy, follows it when it moves, and stops watching on unmount.',
                static fn (array $o): bool => self::tracked($o['position']['first'], 0, 12) && self::tracked($o['position']['moved'], 11.25, 7)
                    && $o['position']['watching'] === ['started' => 1, 'open' => 1] && $o['position']['left_open'] === 0],
            'position-refused' => ['When the visitor refuses their position, the hook reports an error and no position.',
                static fn (array $o): bool => array_key_exists('position', $o['refused']) && $o['refused']['position'] === null && is_string($o['refused']['error']) && $o['refused']['error'] !== ''],
            'fit' => ['fitTo encloses its points at the closest whole zoom (512 px of 800 at zoom 4; 1024 px would not fit), once: the camera can then be set elsewhere.',
                static fn (array $o): bool => self::camera($o['fit']['fitted'], 0, 0, 4) && self::camera($o['fit']['after'], 0, 11.25, 4)],
            'handle' => ['The onReady handle reads the camera, moves its centre and keeps its zoom, fits points, reports changes and stops when unsubscribed; the consumer hears of each move.',
                static fn (array $o): bool => $o['handle']['start'] == ['center' => ['lat' => 0, 'lng' => 0], 'zoom' => 4] && self::camera($o['handle']['centred'], 0, 11.25, 4)
                    && self::camera($o['handle']['fitted'], 0, 0, 3) && $o['handle']['heard'] > 0 && $o['handle']['heard_after_stop'] === 0],

            'hostile-text' => ['Markup in a marker\'s label, icon and id stays text in the tooltip, the pin and the handle, on arrival and as a later marker; nothing runs.',
                static fn (array $o): bool => count($o['hostile']) === 2 && array_filter($o['hostile'], static fn (array $h): bool => ! self::harmless($h)) === []],

            'unmount' => ['Unmounting removes the map and everything it listens to: resizing, clicking and typing afterwards reaches nothing, and a second round leaves no more behind than the first.',
                static fn (array $o): bool => $o['leave']['first']['shown']['pins'] === 4 && self::gone($o['leave']['first']['gone']) && self::gone($o['leave']['poked'])
                    && $o['leave']['poked']['events'] === $o['leave']['first']['gone']['events']
                    && $o['leave']['second']['shown']['pins'] === 4 && self::gone($o['leave']['second']['gone'])
                    && $o['leave']['second']['gone']['listeners'] === $o['leave']['first']['gone']['listeners']],
            'unmount-early' => ['Unmounting before the engine has loaded leaves nothing, reports no error, and the map can be mounted again.',
                static fn (array $o): bool => self::gone($o['leave']['early']) && $o['leave']['early']['listeners'] === $o['leave']['first']['gone']['listeners'] && $o['leave']['back']['pins'] === 4 && $o['leave']['back']['engine'] === 1 && $o['leave']['back']['failed'] === []],
            'unmount-zooming' => ['Unmounting in the middle of a zoom leaves nothing, and nothing throws when the zoom would have ended.',
                static fn (array $o): bool => $o['leave']['zooming']['gliding'] === true && $o['leave']['zooming']['errors'] === [] && self::gone($o['leave']['zooming'])],
            'provider-swap' => ['Giving the map another provider replaces the engine and keeps the consumer\'s camera and markers.',
                static fn (array $o): bool => self::whole($o['swap']) && self::camera($o['swap'], 0, 22.5, 4) && self::over($o['swap']['pins'], 'lighthouse', 400, 240)],
            'provider-swap-early' => ['A provider replaced before the first engine has loaded (as React StrictMode does to every effect in development) still ends in one working map, with no error; the same when the engine is already there.',
                static fn (array $o): bool => self::whole($o['swap_early']['loading']) && self::pins($o['swap_early']['loading']['pins'], self::home())
                    && self::whole($o['swap_early']['loaded']) && self::pins($o['swap_early']['loaded']['pins'], self::home())],

            'server-render' => ['Without a window, both the ES module and the CommonJS build render one empty, labelled placeholder with a height, load no engine, and the position hook answers null.',
                static fn (array $o): bool => self::placeholder($o['server']['esm']) && self::placeholder($o['server']['commonjs'])],
            'hydrate' => ['React takes over that server HTML without a mismatch, keeps the element, and the map appears in it.',
                static fn (array $o): bool => $o['hydrate']['errors'] === [] && $o['hydrate']['kept'] === true && self::pins($o['hydrate']['pins'], self::home())],
            'quiet' => ['The page asked for nothing outside loopback, logged no error, and the browser and servers closed.',
                static fn (array $o, array $d): bool => [$d['blocked'], $d['page_errors'], $d['console_errors'], $d['errors'], $d['closed']] === [[], [], [], [], true]],
        ];
    }

    /** Where each marker stands on the first screen. */
    private static function home(): array
    {
        return ['harbour' => [400, 240], 'mill' => [272, 240], 'quarry' => [528, 112], 'lighthouse' => [656, 240]];
    }

    private static function tiles(array $first): bool
    {
        $expected = [];
        foreach (range(6, 9) as $x) {
            foreach ([7, 8] as $y) {
                $expected["/4/{$x}/{$y}.svg"] = [400 + ($x - 8) * 256, 240 + ($y - 8) * 256];
            }
        }
        $asked = array_values(array_unique($first['asked']));
        $placed = array_filter($first['tiles'], static fn (array $t): bool => isset($expected[$t['path']]) && $t['loaded'] === true
            && self::near($t['left'], $expected[$t['path']][0]) && self::near($t['top'], $expected[$t['path']][1]) && self::near($t['width'], 256) && self::near($t['height'], 256));

        return $asked === array_keys($expected) && count($first['tiles']) === 8 && count($placed) === 8;
    }

    /** @return array<string,mixed> the one pin with this id */
    private static function pin(array $pins, string $id): array
    {
        $found = array_values(array_filter($pins, static fn (array $p): bool => $p['id'] === $id));

        return count($found) === 1 ? $found[0] : [];
    }

    /** The pin stands over this point of the map: centred on it, with its lower tip at it. */
    private static function over(array $pins, string $id, float $x, float $y): bool
    {
        $pin = self::pin($pins, $id);

        return abs(($pin['left'] + $pin['right']) / 2 - $x) <= 4 && $pin['top'] < $y - 13 && $pin['bottom'] >= $y - 1 && $pin['bottom'] <= $y + 14;
    }

    /** Exactly these pins, each over its point, and the distances between them exact to a pixel. */
    private static function pins(array $pins, array $expected): bool
    {
        $ids = array_column($pins, 'id');
        if (count($ids) !== count($expected) || array_diff(array_keys($expected), $ids) !== []) {
            return false;
        }
        $origin = null;
        foreach ($expected as $id => [$x, $y]) {
            $pin = self::pin($pins, $id);
            $offset = [$pin['left'] - $x, $pin['top'] - $y];
            $origin ??= $offset;
            if (! self::over($pins, $id, $x, $y) || ! self::near($offset[0], $origin[0]) || ! self::near($offset[1], $origin[1])) {
                return false;
            }
        }

        return true;
    }

    /** The untinted pins' fill, border and icon, and the ring on the selected one. */
    private static function painted(array $pins, array $fill, array $on, array $ring): bool
    {
        foreach (['harbour', 'mill', 'lighthouse'] as $id) {
            $pin = self::pin($pins, $id);
            if ([array_slice($pin['fill'], 0, 3), array_slice($pin['border'], 0, 3), array_slice($pin['icon'], 0, 3)] !== [$fill, $on, $on]) {
                return false;
            }
        }
        $mill = self::pin($pins, 'mill')['ring'];

        return self::ringed(['pins' => $pins]) === ['mill'] && array_slice($mill, 0, 3) === $ring && $mill[3] > 0;
    }

    /** @return list<string> ids of the pins drawn as selected */
    private static function ringed(array $look): array
    {
        return array_values(array_column(array_filter($look['pins'], static fn (array $p): bool => $p['ring'] !== null), 'id'));
    }

    /** The engine's camera and the consumer's own state both hold this view. */
    private static function camera(array $look, float $lat, float $lng, int $zoom): bool
    {
        foreach (['camera', 'view'] as $of) {
            if (! self::point($look[$of]['center'], $lat, $lng) || $look[$of]['zoom'] !== $zoom) {
                return false;
            }
        }

        return true;
    }

    /** Within a pixel and a half of zoom 4. */
    private static function point(array $position, float $lat, float $lng): bool
    {
        return abs($position['lat'] - $lat) < 0.14 && abs($position['lng'] - $lng) < 0.14;
    }

    private static function near(float|int $actual, float|int $expected): bool
    {
        return abs($actual - $expected) <= 1.5;
    }

    /** @return list<mixed> what the consumer was told, for one callback */
    private static function events(array $look, string $name): array
    {
        return array_values(array_column(array_filter($look['events'], static fn (array $e): bool => $e[0] === $name), 1));
    }

    private static function tracked(array $seen, float $lng, int $accuracy): bool
    {
        return $seen['track']['position'] == ['lat' => 0, 'lng' => $lng] && $seen['track']['accuracy'] === $accuracy && $seen['track']['error'] === null
            && self::pins($seen['pins'], ['me' => [400, 240]]) && self::point($seen['camera']['center'], 0, $lng) && self::point($seen['track']['view']['center'], 0, $lng);
    }

    private static function harmless(array $seen): bool
    {
        $marker = $seen['marker'];

        return $seen['tooltip'] === [$marker['label']] && $seen['selected'] === $marker['id'] && $seen['pin']['id'] === $marker['id'] && $seen['pin']['text'] === $marker['icon']
            && $seen['pin']['title'] === $marker['label'] && $seen['pins'] === 5 && $seen['ran'] === null && $seen['elements'] === 0;
    }

    private static function gone(array $facts): bool
    {
        return [$facts['maps'], $facts['pins'], $facts['engine'], $facts['failed']] === [0, 0, 0, []];
    }

    private static function whole(array $look): bool
    {
        return $look['maps'] === 1 && $look['engine'] === 1 && count($look['pins']) === 4 && self::events($look, 'error') === [];
    }

    private static function placeholder(array $server): bool
    {
        return $server['error'] === null && $server['window'] === 'undefined' && $server['engine_loaded'] === false
            && $server['track'] === ['position' => null, 'accuracy' => null, 'error' => null]
            && preg_match('~^<div [^>]*></div>$~D', $server['html']) === 1 && str_contains($server['html'], 'data-fancy-map="leaflet"')
            && str_contains($server['html'], 'aria-label="Lab island map"') && preg_match('~height: ?[1-9]~', $server['html']) === 1;
    }
}
