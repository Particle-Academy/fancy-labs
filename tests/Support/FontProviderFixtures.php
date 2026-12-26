<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

/** Synthetic catalogue metadata; existing licensed Inter bytes are technical test payloads. */
final class FontProviderFixtures
{
    public const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public const TREE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public static function metadata(string $family = 'Fixture Serif'): string
    {
        return 'name: "'.$family.'"'."\n".'license: "OFL"'."\n".
            'fonts { name: "'.$family.'" style: "normal" weight: 400 filename: "Fixture.ttf" }'."\n".
            'subsets: "latin"'."\n".'subsets: "latin-ext"'."\n".
            'axes { tag: "wght" min_value: 200.0 max_value: 900.0 }'."\n";
    }

    public static function licence(): string
    {
        return file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/OFL.txt'));
    }

    public static function gitBlob(string $bytes): string
    {
        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    public static function css(): string
    {
        $face = static fn (string $subset, string $range): string => '/* '.$subset.' */ @font-face { font-family: \'Fixture Serif\'; font-style: normal; font-weight: 400; font-display: swap; src: url(https://fonts.gstatic.com/s/fixtureserif/v1/font.woff2) format(\'woff2\'); unicode-range: '.$range.'; }';

        return $face('latin-ext', 'U+0100-024F')."\n".$face('latin', 'U+0000-00FF');
    }

    public static function importResponses(): array
    {
        return [
            'https://raw.githubusercontent.com/google/fonts/'.self::REVISION.'/ofl/fixtureserif/OFL.txt' => Http::response(self::licence(), 200, ['Content-Type' => 'text/plain']),
            'https://fonts.googleapis.com/css2*' => Http::response(self::css(), 200, ['Content-Type' => 'text/css']),
            'https://fonts.gstatic.com/s/fixtureserif/v1/font.woff2' => Http::response(file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/InterVariable.woff2')), 200, ['Content-Type' => 'font/woff2']),
        ];
    }

    public static function tree(array $families): array
    {
        $files = [];
        foreach ($families as $directory => $metadata) {
            foreach (['METADATA.pb' => $metadata, 'OFL.txt' => self::licence()] as $name => $bytes) {
                $files[] = ['path' => $directory.'/'.$name, 'mode' => '100644', 'type' => 'blob', 'sha' => self::gitBlob($bytes), 'size' => strlen($bytes)];
            }
        }

        return ['sha' => self::TREE, 'truncated' => false, 'tree' => $files];
    }

    public static function responses(?array $families = null): array
    {
        $families ??= ['ofl/fixtureserif' => self::metadata()];
        $responses = [
            'https://api.github.com/repos/google/fonts/git/ref/heads/main' => Http::response(['ref' => 'refs/heads/main', 'object' => ['sha' => self::REVISION, 'type' => 'commit']], 200, ['Content-Type' => 'application/json']),
            'https://api.github.com/repos/google/fonts/git/commits/'.self::REVISION => Http::response(['sha' => self::REVISION, 'tree' => ['sha' => self::TREE]], 200, ['Content-Type' => 'application/json']),
            'https://api.github.com/repos/google/fonts/git/trees/'.self::TREE.'?recursive=1' => Http::response(self::tree($families), 200, ['Content-Type' => 'application/json']),
        ];
        foreach ($families as $directory => $metadata) {
            $prefix = 'https://raw.githubusercontent.com/google/fonts/'.self::REVISION.'/'.$directory.'/';
            $responses[$prefix.'METADATA.pb'] = Http::response($metadata, 200, ['Content-Type' => 'text/plain']);
            $responses[$prefix.'OFL.txt'] = Http::response(self::licence(), 200, ['Content-Type' => 'text/plain']);
        }

        return $responses;
    }
}
