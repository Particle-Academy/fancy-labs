<?php

declare(strict_types=1);

use App\Lab\InertiaServer\InertiaServerChecks;
use App\Lab\InertiaServer\InertiaServerJsChecks;
use Illuminate\Support\Arr;

/*
 * The fixtures are captures of REAL runs: run-good.json of the package as
 * installed, broken-*.json of copies with one defect each (controls.php says
 * which). tests/Support/inertia-server-js-controls.php recaptures them.
 */

function inertiaJsCapture(string $name = 'run-good'): array
{
    return json_decode((string) file_get_contents(__DIR__."/../Fixtures/inertia-server-js/{$name}.json"), true, flags: JSON_THROW_ON_ERROR);
}

function inertiaJsFailures(array $capture): array
{
    return array_column(InertiaServerJsChecks::evaluate($capture)['failures'], 'check');
}

$controls = require __DIR__.'/../Fixtures/inertia-server-js/controls.php';

test('the installed package passes every shared check and every one of its own', function () {
    $steps = array_column(InertiaServerJsChecks::evaluate(inertiaJsCapture())['steps'], 'pass', 'id');
    $shared = array_column(InertiaServerChecks::evaluate([])['steps'], 'id');

    expect(array_filter($steps))->toHaveCount(24)
        ->and($steps)->toHaveCount(24)->toHaveKeys([...$shared, ...InertiaServerJsChecks::OWN])
        ->and(InertiaServerJsChecks::evaluateHttp(Arr::except(inertiaJsCapture(), 'browser'))['failures'])->toBe([]);
});

test('a package with one real defect fails exactly the checks that defect breaks', function (string $name, array $expected) {
    $capture = inertiaJsCapture('broken-'.$name);

    expect($capture['host_exit'])->toBe(0)
        ->and($capture['port_closed'])->toBeTrue()
        ->and($capture['http_complete'])->toBeTrue()
        ->and(inertiaJsFailures($capture))->toBe($expected);
})->with(array_map(static fn (string $name): array => [$name, $controls[$name][3]], array_keys($controls)));

test('every check of its own is failed by at least one real defect, and every capture has a control', function () use ($controls) {
    $failed = array_unique(array_merge(...array_column($controls, 3)));
    $captures = array_map(static fn (string $f): string => substr(basename($f, '.json'), 7), glob(__DIR__.'/../Fixtures/inertia-server-js/broken-*.json'));

    expect(array_diff(array_column(InertiaServerJsChecks::evaluate([])['steps'], 'id'), $failed))->toBe([])
        ->and($captures)->toEqualCanonicalizing(array_keys($controls));
});

test('missing observations never pass, whatever verdict the capture claims', function () {
    $result = InertiaServerJsChecks::evaluate(['pass' => true, 'steps' => array_fill(0, 24, ['pass' => true])]);

    expect($result['failures'])->toHaveCount(24);
});

// HTTP can be right while the client did something else, so what the browser
// showed is judged on its own.
test('a wrong or missing browser observation fails its check though HTTP was right', function (string $check, string $path, mixed $value) {
    $capture = inertiaJsCapture();
    expect(Arr::has($capture, $path))->toBeTrue();
    Arr::set($capture, $path, $value);

    expect(inertiaJsFailures($capture))->toContain($check)
        ->and(InertiaServerJsChecks::evaluateHttp($capture)['failures'])->toBe([]);
})->with([
    'hostile text ran' => ['page-escaping', 'browser.props.injected', 1],
    'optional prop never arrived' => ['optional', 'browser.props.optional.props', ['stats' => '42 users']],
    'always prop not refreshed' => ['always', 'browser.props.optional.props.flash', 0],
    'one request for both groups' => ['defer', 'browser.props.deferred_requests', [['partial_data' => 'stats,chart']]],
    'deferred prop never arrived' => ['defer', 'browser.props.deferred.props.stats', null],
    'list replaced' => ['merge', 'browser.props.merge.props.feed', [['id' => 2, 'text' => 'two, edited'], ['id' => 3, 'text' => 'three']]],
    'object replaced' => ['deep-merge', 'browser.props.deep.props.chat', ['meta' => ['unread' => 1], 'messages' => ['second']]],
    'once prop lost' => ['once', 'browser.props.once.props.plans', null],
    'once prop computed again' => ['once', 'browser.props.once.plans_delta', 1],
    'client did not say it has it' => ['once', 'browser.props.once.except_once', null],
    'pages out of order' => ['scroll', 'browser.props.scroll_all.props.posts.data', [['id' => 3], ['id' => 4], ['id' => 1], ['id' => 2], ['id' => 5], ['id' => 6]]],
    'previous page appended' => ['scroll', 'browser.props.scroll_requests.0.intent', 'append'],
]);

test('each package is held to its own host: neither accepts the other one\'s reason phrase', function () {
    $node = inertiaJsCapture();
    $python = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/run-good.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column(InertiaServerChecks::evaluate($node)['failures'], 'check'))->toContain('infrastructure', 'page-escaping')
        ->and(array_column(InertiaServerChecks::evaluate($python)['failures'], 'check'))->toBe([])
        ->and(inertiaJsFailures($python))->toContain('infrastructure', ...array_slice(InertiaServerJsChecks::OWN, 1));
});
