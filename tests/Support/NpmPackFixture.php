<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Phar;
use PharData;

/** Real small archives for tests that fake npm, including its integrity receipt. */
final class NpmPackFixture
{
    public static function make(string $path, string $name, string $version, array $files = [], array $manifest = []): array
    {
        File::ensureDirectoryExists(dirname($path));
        $tar = $path.'.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => $name, 'version' => $version] + $manifest));
        foreach ($files as $relative => $bytes) {
            $archive->addFromString('package/'.$relative, $bytes);
        }
        $archive->compress(Phar::GZ);
        unset($archive);
        File::move($tar.'.gz', $path);
        File::delete($tar);

        return ['name' => $name, 'version' => $version, 'filename' => basename($path),
            'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $path, true))];
    }
}
