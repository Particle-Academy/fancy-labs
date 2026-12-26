<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\GoogleFontMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleFontMetadataTest extends TestCase
{
    private static function metadata(): string
    {
        return <<<'META'
name: "Fixture Serif"
designer: "Synthetic test ©"
license: "OFL"
category: "SERIF"
fonts { name: "Fixture Serif" style: "normal" weight: 400 filename: "Fixture[wght].ttf" }
fonts { name: "Fixture Serif" style: "italic" weight: 400 filename: "Fixture-Italic[wght].ttf" }
subsets: "menu"
subsets: "latin-ext"
subsets: "latin"
axes { tag: "opsz" min_value: 8.0 max_value: 60.0 }
axes { tag: "wght" min_value: 200.0 max_value: 900.0 }
source { repository_url: "https://example.invalid/font" commit: "test-only" }
META;
    }

    public function test_reads_the_bounded_metadata_shape_without_fetching_fonts_or_trusting_repository_urls(): void
    {
        $text = self::metadata();
        self::assertSame([
            'family' => 'Fixture Serif', 'source' => 'google', 'catalogueRevision' => str_repeat('a', 40),
            'metadataPath' => 'ofl/fixtureserif/METADATA.pb', 'metadataSha256' => hash('sha256', $text),
            'licencePath' => 'ofl/fixtureserif/OFL.txt', 'licence' => 'OFL-1.1',
            'weights' => [400], 'weightRange' => [200, 900], 'styles' => ['italic', 'normal'], 'subsets' => ['latin', 'latin-ext'],
        ], GoogleFontMetadata::read($text, 'ofl/fixtureserif', str_repeat('a', 40)));
    }

    public function test_nonvariable_families_keep_their_exact_static_weights(): void
    {
        $text = preg_replace('/axes \{[^}]*\}/', '', self::metadata());
        $text = str_replace('style: "italic" weight: 400', 'style: "normal" weight: 700', $text);
        $entry = GoogleFontMetadata::read($text, 'ofl/fixtureserif', str_repeat('a', 40));
        self::assertSame([400, 700], $entry['weights']);
        self::assertNull($entry['weightRange']);
        self::assertSame(['normal'], $entry['styles']);
    }

    public static function invalidMetadata(): iterable
    {
        yield [''];
        yield [self::metadata()."\nname: \"Duplicate\""];
        yield [str_replace('license: "OFL"', 'license: "APACHE2"', self::metadata())];
        yield [str_replace('style: "italic"', 'style: "oblique"', self::metadata())];
        yield [str_replace('weight: 400', 'weight: 1001', self::metadata())];
        yield [str_replace('min_value: 200.0 max_value: 900.0', 'min_value: 900.0 max_value: 200.0', self::metadata())];
        yield [self::metadata()."\nunknown {"];
        yield [str_replace('"Synthetic test ©"', '"bad\\q"', self::metadata())];
        yield 'valid root with axis data nine records deep' => [self::metadata().'axes { tag: "opsz" '.str_repeat('x {', 8).'x: 1 '.str_repeat('}', 8).'}'];
        yield 'valid root beyond token cap' => [self::metadata().str_repeat('x: 1 ', 1400)];
        yield [self::metadata().str_repeat(' ', 65537)];
        yield [str_replace('name: "Fixture Serif" style: "normal"', 'name: "Wrong Family" style: "normal"', self::metadata())];
        yield [str_replace('name: "Fixture Serif"', 'name "Fixture Serif"', self::metadata())];
        yield [str_replace('"Fixture Serif"', 'FixtureSerif', self::metadata())];
    }

    #[DataProvider('invalidMetadata')]
    public function test_malformed_or_unsupported_catalogue_data_is_refused(string $text): void
    {
        $this->expectException(FontImportRefused::class);
        GoogleFontMetadata::read($text, 'ofl/fixtureserif', str_repeat('a', 40));
    }

    public function test_directory_is_not_an_operator_supplied_url_or_traversal(): void
    {
        $this->expectException(FontImportRefused::class);
        GoogleFontMetadata::read(self::metadata(), 'https://evil.test/font', str_repeat('a', 40));
    }
}
