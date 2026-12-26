<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProviderHttp;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FontProviderHttpTest extends TestCase
{
    private function provider(?int $deadline = null): FontProviderHttp
    {
        return new FontProviderHttp(Http::getFacadeRoot(), $deadline);
    }

    private static function fontBytes(): string
    {
        return file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/InterVariable.woff2'));
    }

    private function refusal(callable $run, string $reason): void
    {
        try {
            $run();
            $this->fail('Expected a font provider refusal.');
        } catch (FontImportRefused $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame('Site font import refused: '.$reason, $error->getMessage());
        }
    }

    public function test_css2_query_is_constructed_from_family_and_sorted_variants_with_a_fixed_profile(): void
    {
        Http::fake(['*' => Http::response('fixture CSS data', 200, ['Content-Type' => 'text/css'])]);
        $this->assertSame('fixture CSS data', $this->provider()->css('Source Serif 4', [700, 400], ['italic', 'normal']));
        Http::assertSent(function ($request): bool {
            $parts = parse_url($request->url());
            parse_str($parts['query'], $query);
            $this->assertSame('https', $parts['scheme']);
            $this->assertSame('fonts.googleapis.com', $parts['host']);
            $this->assertSame('/css2', $parts['path']);
            $this->assertSame(['family' => 'Source Serif 4:ital,wght@0,400;0,700;1,400;1,700', 'display' => 'swap'], $query);
            $this->assertSame(['identity'], $request->header('Accept-Encoding'));
            $this->assertStringContainsString('Chrome/', $request->header('User-Agent')[0]);

            return true;
        });
        Http::assertSentCount(1);
    }

    public function test_official_metadata_paths_are_revision_pinned_and_licences_are_not_caller_urls(): void
    {
        Http::fake(['*' => Http::response('metadata data', 200, ['Content-Type' => 'text/plain'])]);
        $this->assertSame('metadata data', $this->provider()->metadata(str_repeat('a', 40), 'ofl/sourceserif4'));
        Http::assertSent(fn ($request) => $request->url() === 'https://raw.githubusercontent.com/google/fonts/'.str_repeat('a', 40).'/ofl/sourceserif4/METADATA.pb');
    }

    public function test_woff2_is_returned_unmodified_after_bounded_header_inspection(): void
    {
        $bytes = self::fontBytes();
        Http::fake(['*' => Http::response($bytes, 200, ['Content-Type' => 'font/woff2', 'Content-Length' => strlen($bytes)])]);
        $this->assertSame($bytes, $this->provider()->font('https://fonts.gstatic.com/s/fixture/v1/font.woff2'));
    }

    public static function invalidUrls(): iterable
    {
        foreach (['http://fonts.gstatic.com/s/a/v1/a.woff2', 'https://evil.test/s/a/v1/a.woff2', '//fonts.gstatic.com/s/a/v1/a.woff2',
            'https://fonts.gstatic.com:443/s/a/v1/a.woff2', 'https://fonts.gstatic.com@evil.test/s/a/v1/a.woff2',
            'https://fonts.gstatic.com/s/a/v1/a.woff2?key=private', 'https://fonts.gstatic.com/s/a/v1/%2e%2e/a.woff2',
            'https://fonts.gstatic.com/s/a/v1/a.woff2#fragment', 'https://fonts.gstatic.com/s/a/v1/../a.woff2',
            'data:font/woff2;base64,AAAA'] as $url) {
            yield [$url];
        }
    }

    #[DataProvider('invalidUrls')]
    public function test_foreign_or_noncanonical_font_sources_are_refused_before_any_request(string $url): void
    {
        Http::fake(['*' => Http::response(self::fontBytes(), 200, ['Content-Type' => 'font/woff2'])]);
        $this->refusal(fn () => $this->provider()->font($url), 'font_provider_refused');
        Http::assertNothingSent();
    }

    public function test_redirects_and_provider_errors_never_retry_or_follow_location(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.test/collect'])]);
        $this->refusal(fn () => $this->provider()->font('https://fonts.gstatic.com/s/a/v1/a.woff2'), 'font_provider_refused');
        Http::assertSentCount(1);
    }

    public function test_a_huge_declared_length_is_refused_before_reading_the_body(): void
    {
        Http::fake(['*' => Http::response('small', 200, ['Content-Type' => 'font/woff2', 'Content-Length' => 4194305])]);
        $this->refusal(fn () => $this->provider()->font('https://fonts.gstatic.com/s/a/v1/a.woff2'), 'font_import_limit');
    }

    public function test_chunked_oversized_bytes_are_also_refused(): void
    {
        Http::fake(['*' => Http::response(str_repeat('a', 4194305), 200, ['Content-Type' => 'font/woff2'])]);
        $this->refusal(fn () => $this->provider()->font('https://fonts.gstatic.com/s/a/v1/a.woff2'), 'font_import_limit');
    }

    public static function badHeaders(): iterable
    {
        yield [['Content-Type' => 'text/css', 'Content-Length' => 100]];
        yield [['Content-Type' => 'text/css', 'Content-Encoding' => 'gzip']];
        yield [['Content-Type' => 'text/html']];
        yield [['Content-Type' => 'text/css', 'Content-Length' => 'invalid']];
    }

    #[DataProvider('badHeaders')]
    public function test_length_mismatch_encoding_and_content_type_are_explicit_refusals(array $headers): void
    {
        Http::fake(['*' => Http::response('small', 200, $headers)]);
        $this->refusal(fn () => $this->provider()->css('Source Serif 4', [400], ['normal']), 'font_provider_refused');
    }

    public function test_real_client_options_disable_redirects_decoding_and_cookies_and_bound_both_timeouts(): void
    {
        Http::fake(function ($request, array $options) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertFalse($options['decode_content']);
            $this->assertTrue($options['stream']);
            $this->assertFalse($options['cookies']);
            $this->assertGreaterThan(0, $options['timeout']);
            $this->assertLessThanOrEqual(30, $options['timeout']);
            $this->assertGreaterThan(0, $options['connect_timeout']);
            $this->assertLessThanOrEqual(10, $options['connect_timeout']);
            $this->assertSame([], $request->header('Authorization'));
            $this->assertSame([], $request->header('Cookie'));

            return Http::response('small', 200, ['Content-Type' => 'text/css']);
        });
        $this->assertSame('small', $this->provider()->css('Source Serif 4', [400], ['normal']));
    }

    public function test_invalid_family_and_expired_total_budget_make_no_request(): void
    {
        Http::fake(['*' => Http::response('not used', 200, ['Content-Type' => 'text/css'])]);
        $this->refusal(fn () => $this->provider()->css('https://evil.test/font', [400], ['normal']), 'font_provider_refused');
        $this->refusal(fn () => $this->provider(0)->css('Source Serif 4', [400], ['normal']), 'font_import_limit');
        Http::assertNothingSent();
    }

    public function test_transport_diagnostics_never_leak_into_the_refusal(): void
    {
        Http::fake(fn () => throw new \RuntimeException('private diagnostic content'));
        $this->refusal(fn () => $this->provider()->css('Source Serif 4', [400], ['normal']), 'font_provider_refused');
    }
}
