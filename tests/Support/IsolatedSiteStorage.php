<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

final class IsolatedSiteStorage
{
    public static function fake(callable $beforeDestroy): LocalFilesystemAdapter
    {
        $disk = Storage::fake('site-reference-'.bin2hex(random_bytes(12)));
        Storage::set('local', $disk);
        $root = $disk->path('');
        $beforeDestroy(static fn () => File::deleteDirectory($root));

        return $disk;
    }
}
