<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

/** @return list<string> the errors that count, after the calls in $script */
function kitSiteConsoleErrors(string $script): array
{
    $module = 'file:///'.ltrim(str_replace(DIRECTORY_SEPARATOR, '/', base_path('lanes/node/kit-site/console-errors.mjs')), '/');
    $result = Process::input(<<<JS
        import { consoleErrors } from '{$module}';
        const log = { errors: [] };
        const base = 'http://127.0.0.1:1234/s1';
        const gone = 'Failed to load resource: the server responded with a status of 410 (Gone)';
        const page = consoleErrors(log, base);
        {$script}
        console.log(JSON.stringify(log.errors));
        JS)->run(['node', '--input-type=module', '-']);

    expect($result->exitCode())->toBe(0, $result->errorOutput());

    return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
}

it('sets aside the answer an open page gets once the driver ends its session', function () {
    expect(kitSiteConsoleErrors('page.end(); page.record(gone, base + "/poll");'))->toBe([]);
});

it('reports the same answer while the session is running, with its address and no token', function () {
    $errors = kitSiteConsoleErrors('page.record(gone, base + "/poll?token=secret"); page.end();');

    expect($errors)->toHaveCount(1)
        ->and($errors[0])->toContain('410 (Gone) [http://127.0.0.1:1234/s1/poll]')
        ->not->toContain('secret');
});

it('reports every other error after the session ended', function (string $call) {
    expect(kitSiteConsoleErrors("page.end(); {$call}"))->toHaveCount(1);
})->with([
    'another status' => ['page.record(gone.replace("410", "500"), base + "/poll");'],
    'another session' => ['page.record(gone, "http://127.0.0.1:1234/s10/poll");'],
    'the site itself' => ['page.record(gone, "http://127.0.0.1:8000/api");'],
    'a script error' => ['page.record("TypeError: x is undefined", "");'],
]);

it('reports a page that keeps asking after it was told', function () {
    expect(kitSiteConsoleErrors('page.end(); for (let i = 0; i < 5; i++) page.record(gone, base + "/poll");'))->toHaveCount(3);
});
