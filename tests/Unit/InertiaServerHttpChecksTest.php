<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\InertiaServer\InertiaServerChecks;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Synthetic HTTP boundary data; real current/old-host captures are separate. */
final class InertiaServerHttpChecksTest extends TestCase
{
    private function judge(array $capture): array
    {
        self::assertTrue(method_exists(InertiaServerChecks::class, 'evaluateHttp'), 'HTTP must be judged independently of browser setup.');

        return InertiaServerChecks::evaluateHttp($capture);
    }

    public function test_http_observations_can_be_judged_with_no_browser_evidence(): void
    {
        $capture = $this->capture();
        self::assertArrayNotHasKey('browser', $capture);
        self::assertSame([], $this->judge($capture)['failures']);
        $capture['errors'] = ['Browser unavailable; HTTP observations already complete.'];
        self::assertSame([], $this->judge($capture)['failures']);
    }

    #[DataProvider('corruptions')]
    public function test_http_guard_cannot_be_satisfied_by_unrelated_browser_success(string $check, string $path, mixed $bad): void
    {
        $capture = $this->capture();
        $capture['browser'] = ['all_passed' => true];
        Arr::set($capture, $path, $bad);
        self::assertContains($check, array_column($this->judge($capture)['failures'], 'check'));
    }

    public static function corruptions(): array
    {
        return [
            ['title-escaping', 'http.first.body', '<title>Protocol <&> fixture</title>'],
            ['page-escaping', 'http.first.page_source', '{"unsafe":"<script>unescaped</script>"}'],
            ['vary', 'http.first.headers.vary', null],
            ['vary', 'http.visit.headers.vary', null],
            ['plain-partial', 'http.plain_partial.page.props', ['counter' => 1]],
            ['plain-location', 'http.plain_location.2.status', 302],
            ['back-port', 'http.back.port.location', '/form?x=1'],
            ['back-port', 'http.back.port.referer', 'http://127.0.0.1:4100/form?x=1'],
            ['partial', 'http.partial.data.props.extra', 'leaked'],
            ['form-errors', 'http.form.data.props.errors.name', ['Name required']],
            ['redirects', 'http.redirects.DELETE.status', 302],
            ['stale-version', 'http.stale.handler_delta', 1],
            ['http-infrastructure', 'http_complete', false],
        ];
    }

    #[DataProvider('realBrokenHosts')]
    public function test_real_http_only_broken_hosts_catch_each_added_guard(string $control, array $expected): void
    {
        $capture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/http-broken-'.$control.'.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $capture['driver_exit']);
        self::assertSame(0, $capture['host_exit']);
        self::assertTrue($capture['port_closed']);
        self::assertSame($expected, array_column($this->judge($capture)['failures'], 'check'));
    }

    public static function realBrokenHosts(): array
    {
        return [
            ['title', ['title-escaping']],
            ['page', ['first-load', 'page-escaping']],
            ['vary', ['vary']],
            ['plain-partial', ['plain-partial']],
            ['plain-location', ['plain-location']],
            ['back-port', ['back-port']],
        ];
    }

    public function test_the_old_real_host_fails_title_escaping_on_a_successful_http_response_without_a_browser(): void
    {
        $capture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/old-020-http-partial.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $capture['http']['first']['status']);
        self::assertStringContainsString('<title>Protocol <&> fixture</title>', $capture['http']['first']['body']);
        self::assertSame([], $capture['browser']);
        self::assertSame(0, $capture['host_exit']);
        self::assertTrue($capture['port_closed']);
        $steps = array_column($this->judge($capture)['steps'], null, 'id');
        self::assertFalse($steps['title-escaping']['pass']);
    }

    private function capture(): array
    {
        $capture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/inertia-server/run-good.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($capture['browser']);
        $capture['http_complete'] = true;
        $capture['http_errors'] = [];
        $capture['origin'] = 'http://127.0.0.1:4100';
        $unsafe = '</script><script data-lab-page>globalThis.__page_injected=1</script>&\'"';
        $page = ['component' => 'Home', 'props' => ['title' => 'Start', 'unsafe' => $unsafe], 'url' => '/', 'version' => 'build-one'];
        $capture['http']['first'] = ['status' => 200, 'headers' => ['content-type' => 'text/html', 'vary' => 'X-Inertia'],
            'body' => '<title>Protocol &lt;&amp;&gt; fixture</title>', 'page' => $page,
            'page_source' => json_encode($page, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_THROW_ON_ERROR)];
        $capture['http']['visit'] = ['status' => 200, 'headers' => ['x-inertia' => 'true', 'vary' => 'X-Inertia'],
            'data' => ['component' => 'Users', 'props' => ['title' => 'Users']]];
        $capture['http']['plain_partial'] = ['status' => 200, 'headers' => ['content-type' => 'text/html'],
            'page' => ['component' => 'Users', 'props' => ['title' => 'Users', 'counter' => 2, 'omitted' => 'not requested']]];
        $capture['http']['plain_location'] = array_map(static function (array $row): array {
            if (in_array($row['id'], ['external', 'relative'], true)) {
                $row['status'] = 302;
            }

            return $row;
        }, $capture['http']['location']);
        $capture['http']['back']['port'] = ['status' => 303, 'location' => '/fallback', 'referer' => 'http://127.0.0.1:4101/form?x=1'];

        return $capture;
    }
}
