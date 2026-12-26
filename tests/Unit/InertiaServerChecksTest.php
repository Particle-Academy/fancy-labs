<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\InertiaServer\InertiaServerChecks;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InertiaServerChecksTest extends TestCase
{
    private function capture(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/run-good.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_retained_real_http_and_browser_observations_pass(): void
    {
        $result = InertiaServerChecks::evaluate($this->capture());
        self::assertCount(15, $result['steps']);
        self::assertSame([], $result['failures']);
        self::assertSame('first-load', $result['steps'][0]['call'] ?? null);
        self::assertArrayHasKey('body', $this->capture()['http']['partial']);
        self::assertArrayNotHasKey('final_method', $this->capture()['http']['redirects']['DELETE']);
        self::assertSame('GET', $this->capture()['browser']['redirects']['DELETE']['final_method']);
    }

    #[DataProvider('corruptions')]
    public function test_corrupt_or_missing_observations_refuse_their_check(string $check, string $path, mixed $value): void
    {
        $capture = $this->capture();
        Arr::set($capture, $path, $value);
        self::assertContains($check, array_column(InertiaServerChecks::evaluate($capture)['failures'], 'check'));
    }

    public static function corruptions(): array
    {
        return [
            'first page' => ['first-load', 'browser.first.component', 'Other'],
            'wrong protocol schema' => ['first-load', 'schema', 'not-the-protocol'],
            'full reload instead of visit' => ['visit', 'browser.visit.nonce', 'different'],
            'partial leak' => ['partial', 'http.partial.data.props.unrequested', 'leaked'],
            'missing partial' => ['partial', 'http.partial', null],
            'nested errors' => ['form-errors', 'browser.form.errors.name', ['Name required']],
            'put replays' => ['redirects', 'http.redirects.PUT.status', 302],
            'delete replays' => ['redirects', 'browser.redirects.DELETE.final_method', 'DELETE'],
            'stale reaches handler' => ['stale-version', 'http.stale.handler_delta', 1],
            'stale never reloads' => ['stale-version', 'browser.stale.version', 'build-one'],
            'stale missing location' => ['stale-version', 'http.stale.headers.x-inertia-location', null],
            'stale missing version' => ['stale-version', 'http.stale.headers.x-inertia-version', null],
            'same-site back' => ['back', 'http.back.same.location', '/wrong'],
            'foreign back' => ['back', 'http.back.foreign.location', 'https://elsewhere.invalid/form'],
            'invalid destination' => ['location', 'http.location.2.status', 409],
            'missing destination' => ['location', 'http.location', []],
            'failed driver' => ['infrastructure', 'driver_exit', 1],
            'failed host' => ['infrastructure', 'host_exit', 1],
            'host exception' => ['infrastructure', 'host_errors', ['RuntimeError']],
            'open port' => ['infrastructure', 'port_closed', false],
            'application error' => ['infrastructure', 'page_errors', ['Unexpected error']],
            'other console diagnostic' => ['infrastructure', 'console_errors', ['Unexpected error']],
            'wrong diagnostic URL' => ['infrastructure', 'console_events.0.url', 'http://127.0.0.1:1/unrelated'],
            'no matching response' => ['infrastructure', 'browser.stale.responses', []],
        ];
    }

    public function test_missing_observations_never_pass_even_if_a_driver_supplies_a_verdict(): void
    {
        $result = InertiaServerChecks::evaluate(['pass' => true, 'steps' => array_fill(0, 15, ['pass' => true])]);
        self::assertCount(15, $result['steps']);
        self::assertCount(15, $result['failures']);
        self::assertSame([], array_filter($result['steps'], static fn (array $s): bool => $s['pass']));
    }

    #[DataProvider('brokenHosts')]
    public function test_real_broken_host_captures_fail_their_intended_checks(string $control, array $expected): void
    {
        $capture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/broken-'.$control.'.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $capture['driver_exit']);
        self::assertSame(0, $capture['host_exit']);
        self::assertTrue($capture['port_closed']);
        self::assertSame($expected, array_column(InertiaServerChecks::evaluate($capture)['failures'], 'check'));
    }

    public static function brokenHosts(): array
    {
        return [
            ['partial', ['partial']],
            ['redirect', ['redirects', 'infrastructure']],
            ['version', ['stale-version']],
            ['back', ['back']],
            ['location', ['location', 'plain-location']],
        ];
    }
}
