<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\GoogleFontCss;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleFontCssTest extends TestCase
{
    private static function face(string $subset = 'latin', string $source = 'https://fonts.gstatic.com/s/sourceserif4/v13/example.woff2', string $weight = '400', string $style = 'normal'): string
    {
        return '/* '.$subset.' */ @font-face { font-family: \'Source Serif 4\'; font-style: '.$style.'; font-weight: '.$weight.'; font-display: swap; src: url('.$source.') format(\'woff2\'); unicode-range: '.($subset === 'latin' ? 'U+0000-00FF, U+0131' : 'U+0100-024F').'; }';
    }

    public function test_only_supported_descriptors_survive_in_original_shard_order(): void
    {
        $faces = GoogleFontCss::parse(self::face('latin-ext')."\n".self::face(), 'Source Serif 4', [400], ['normal'], ['latin', 'latin-ext']);
        self::assertSame([
            ['source' => 'https://fonts.gstatic.com/s/sourceserif4/v13/example.woff2', 'weight' => 400, 'style' => 'normal', 'unicodeRange' => 'U+0100-024F', 'subset' => 'latin-ext'],
            ['source' => 'https://fonts.gstatic.com/s/sourceserif4/v13/example.woff2', 'weight' => 400, 'style' => 'normal', 'unicodeRange' => 'U+0000-00FF, U+0131', 'subset' => 'latin'],
        ], $faces);
    }

    public function test_static_italic_and_variable_ranges_cover_requested_variants(): void
    {
        $faces = GoogleFontCss::parse(self::face(weight: '200 900', style: 'italic'), 'Source Serif 4', [400, 700], ['italic'], ['latin']);
        self::assertSame([200, 900], $faces[0]['weight']);
        self::assertSame('italic', $faces[0]['style']);
    }

    public static function hostileCss(): iterable
    {
        yield 'import' => ['@import url(https://evil.test/a.css);'.self::face()];
        yield 'foreign source' => [self::face(source: 'https://evil.test/a.woff2')];
        yield 'protocol relative' => [self::face(source: '//fonts.gstatic.com/s/sourceserif4/v13/a.woff2')];
        yield 'userinfo' => [self::face(source: 'https://fonts.gstatic.com@evil.test/s/a/v1/a.woff2')];
        yield 'port' => [self::face(source: 'https://fonts.gstatic.com:443/s/a/v1/a.woff2')];
        yield 'query' => [self::face(source: 'https://fonts.gstatic.com/s/a/v1/a.woff2?x=1')];
        yield 'encoded traversal' => [self::face(source: 'https://fonts.gstatic.com/s/a/v1/%2e%2e/a.woff2')];
        yield 'CSS escape' => [self::face(source: 'https://fonts.gsta\\74ic.com/s/a/v1/a.woff2')];
        yield 'stray at in family' => [str_replace("'Source Serif 4'", "'Source@Serif 4'", self::face())];
        yield 'stray backslash in family' => [str_replace("'Source Serif 4'", "'Source\\Serif 4'", self::face())];
        yield 'local source' => [str_replace('src: url(', 'src: local(Inter),url(', self::face())];
        yield 'wrong family' => [str_replace('Source Serif 4', 'Other Family', self::face())];
        yield 'unknown descriptor' => [str_replace('font-display: swap;', 'font-display: swap; font-feature-settings: normal;', self::face())];
        yield 'duplicate descriptor' => [str_replace('font-display: swap;', 'font-display: swap; font-display: block;', self::face())];
        yield 'unknown construct' => [self::face().' body { color:red; }'];
        yield 'missing unicode' => [preg_replace('/unicode-range:[^;]*;/', '', self::face())];
        yield 'bad unicode' => [str_replace('U+0000-00FF, U+0131', 'U+110000', self::face())];
        yield 'unicode ligature' => [str_replace('U+0000-00FF, U+0131', "U+\u{fb00}", self::face())];
        yield 'CSS closing tag' => [str_replace('U+0000-00FF, U+0131', '</style>', self::face())];
        yield 'bad range' => [self::face(weight: '900 200')];
        yield 'fractional weight' => [self::face(weight: '400.5')];
        yield 'unsupported style' => [self::face(style: 'oblique')];
        yield 'unterminated comment' => ['/* latin '.self::face()];
        yield 'inline comment concatenation' => [str_replace('gstatic', 'gsta/* x */tic', self::face())];
        yield 'duplicate face' => [self::face().self::face()];
        yield 'empty CSS' => [''];
    }

    #[DataProvider('hostileCss')]
    public function test_untrusted_provider_css_is_refused(string $css): void
    {
        $this->expectException(FontImportRefused::class);
        GoogleFontCss::parse($css, 'Source Serif 4', [400], ['normal'], ['latin']);
    }

    public function test_required_variants_and_subsets_cannot_disappear(): void
    {
        $this->expectException(FontImportRefused::class);
        GoogleFontCss::parse(self::face(), 'Source Serif 4', [400], ['normal'], ['latin', 'latin-ext']);
    }

    public function test_size_and_face_caps_are_enforced(): void
    {
        $this->expectException(FontImportRefused::class);
        GoogleFontCss::parse(self::face().str_repeat(' ', 1048577), 'Source Serif 4', [400], ['normal'], ['latin']);
    }

    public function test_face_cap_refuses_unique_otherwise_valid_faces(): void
    {
        $subsets = array_map(static fn (int $i): string => 'latin'.$i, range(1, 32));
        $weights = range(300, 1000, 100);
        $css = '';
        foreach ($subsets as $subset) {
            foreach ($weights as $weight) {
                foreach (['normal', 'italic'] as $style) {
                    $css .= self::face($subset, weight: (string) $weight, style: $style);
                }
            }
        }
        $this->expectException(FontImportRefused::class);
        GoogleFontCss::parse($css, 'Source Serif 4', $weights, ['normal', 'italic'], $subsets);
    }
}
