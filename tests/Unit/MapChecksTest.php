<?php

declare(strict_types=1);

use App\Lab\Map\MapChecks;
use Illuminate\Support\Arr;

/*
 * The fixtures are captures of REAL runs of lanes/map/driver.mjs: run-good.json
 * of the installed candidate, broken-*.json of copies with one planted defect
 * each (controls.php says which). tests/Support/map-controls.php recaptures them.
 * run-c03a7f2.json is fancy-map as it was before its first lab run found five
 * defects in it.
 */

function mapCapture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/../Fixtures/map/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> */
function mapFailures(array $driver): array
{
    return array_column(MapChecks::evaluate($driver)['failures'], 'check');
}

$controls = require __DIR__.'/../Fixtures/map/controls.php';

test('the package passes every check, and the commit before its fixes fails the ones it broke', function () {
    expect(mapFailures(mapCapture('run-good')))->toBe([])
        ->and(mapFailures(mapCapture('run-c03a7f2')))->toBe(['view-set-any-time', 'label-update', 'unmount-zooming', 'provider-swap', 'provider-swap-early', 'quiet'])
        ->and(MapChecks::names())->toHaveCount(35);
});

test('a package with one planted defect fails exactly the checks that defect breaks', function (string $name, array $expected) {
    $capture = mapCapture('broken-'.$name);

    expect($capture['errors'])->toBe([])
        ->and($capture['closed'])->toBeTrue()
        ->and(mapFailures($capture))->toBe($expected);
})->with(array_map(static fn (string $name): array => [$name, $controls[$name][3]], array_keys($controls)));

test('every check is failed by at least one real run, and every capture has a control', function () use ($controls) {
    $failed = array_merge(...array_column($controls, 3));
    $captures = array_map(static fn (string $f): string => substr(basename($f, '.json'), 7), glob(__DIR__.'/../Fixtures/map/broken-*.json'));

    expect(array_diff(MapChecks::names(), $failed))->toBe([])
        ->and($captures)->toEqualCanonicalizing(array_keys($controls));
});

test('missing observations never pass, whatever verdict the capture claims', function () {
    expect(mapFailures([]))->toBe(MapChecks::names())
        ->and(mapFailures(['pass' => true, 'observations' => ['pass' => true]]))->toBe(MapChecks::names());
});

test('a coordinate that was never read is not taken for zero', function () {
    $capture = mapCapture('run-good');
    unset($capture['observations']['click']['events'][2][1]['lat']);

    expect(mapFailures($capture))->toBe(['map-click']);
});

test('a scenario the driver could not finish fails its own checks and the quiet one', function () {
    $capture = mapCapture('run-good');
    $capture['observations']['follow'] = null;
    $capture['errors'][] = 'follow: page closed';

    expect(mapFailures($capture))->toBe(['follow', 'quiet']);
});

// One wrong fact in an otherwise good run: what the planted defects do not reach.
test('a wrong fact fails its check and no other', function (string $check, string $path, mixed $value) {
    $capture = mapCapture('run-good');
    expect(Arr::has($capture, $path))->toBeTrue($path);
    Arr::set($capture, $path, $value);

    expect(mapFailures($capture))->toBe([$check]);
})->with([
    'nothing ran' => ['executed', 'coverage.packages', []],
    'a script nobody can place' => ['executed', 'coverage.unmapped', ['http://127.0.0.1/assets/other.js']],
    'two maps' => ['surface', 'observations.first.maps', 2],
    'a tile that never arrived' => ['tiles', 'observations.first.tiles.0.loaded', false],
    'a tile on another place' => ['tiles', 'observations.first.tiles.3.left', 0],
    'a pin off its position' => ['markers', 'observations.first.pins.1.left', 300],
    'dark theme not followed' => ['theme-palette', 'observations.theme.seen.site_dark.0.fill', [11, 110, 79, 1]],
    'a ring one shade off' => ['theme-pin-tokens', 'observations.theme.seen.own_dark.1.ring', [134, 239, 173, 0.5]],
    'the consumer was told of a theme' => ['theme-live', 'observations.theme.told', 1],
    'the pan ended elsewhere' => ['view-pan', 'observations.pan.panned.view.center.lng', 11.5],
    'an animation ended short' => ['view-set-any-time', 'observations.interrupt.view.camera.zoom', 5],
    'engine and consumer disagree' => ['view-zoom', 'observations.zoom.view.zoom', 4],
    'two selected' => ['select-set', 'observations.select.cleared.pins.0.ring', [37, 99, 235, 0.5]],
    'one more position watch' => ['position', 'observations.position.watching.open', 2],
    'markup in the tooltip' => ['hostile-text', 'observations.hostile.1.elements', 1],
    'hostile code ran' => ['hostile-text', 'observations.hostile.0.ran', 1],
    'a listener left behind' => ['unmount', 'observations.leave.second.gone.listeners', 99],
    'an engine left behind' => ['unmount-early', 'observations.leave.early.engine', 1],
    'the server loaded the engine' => ['server-render', 'observations.server.esm.engine_loaded', true],
    'the placeholder was thrown away' => ['hydrate', 'observations.hydrate.kept', false],
    'a request left loopback' => ['quiet', 'blocked', ['https://tile.example.com/4/7/7.png']],
    'the browser stayed open' => ['quiet', 'closed', false],
]);
