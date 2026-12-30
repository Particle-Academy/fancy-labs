<?php

declare(strict_types=1);

namespace Tests\Unit;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrismReleaseFloorTest extends TestCase
{
    public static function packages(): iterable
    {
        yield 'core' => ['prism', '0.157.1'];
        yield 'mcp' => ['prism-mcp', '0.4.0'];
        yield 'browser' => ['prism-browser', '0.5.0'];
        yield 'harness' => ['prism-harness', '0.26.13'];
    }

    #[DataProvider('packages')]
    public function test_the_coordinated_release_is_required_and_installed(string $package, string $version): void
    {
        $name = 'particle-academy/'.$package;
        $manifest = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('>='.$version.' <1.0', $manifest['require'][$name]);
        $this->assertSame($version, ltrim((string) InstalledVersions::getPrettyVersion($name), 'v'));
    }
}
