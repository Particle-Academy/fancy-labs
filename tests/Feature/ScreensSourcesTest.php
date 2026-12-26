<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensSources;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ScreensSourcesTest extends TestCase
{
    private function fixture(): array
    {
        $this->assertTrue(class_exists(ScreensSources::class), 'Screens needs its own source proof on main, without360.');
        $root = storage_path('framework/testing/screens-sources-'.bin2hex(random_bytes(6)));
        foreach (['app/main.tsx', 'dist/index.html', 'package.json', 'package-lock.json', 'ssr.mjs', 'vite.config.mjs', 'dependency-guard.mjs'] as $name) {
            File::ensureDirectoryExists(dirname($root.'/'.$name));
            File::put($root.'/'.$name, 'original '.$name);
        }
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        $info = ScreensSources::record($root, ['key' => 'unit-fixture', 'candidate' => ['name' => '@particle-academy/fancy-screens', 'commit' => str_repeat('a', 40)]]);
        File::put($root.'/.fixture.json', json_encode($info, JSON_THROW_ON_ERROR));

        return [$root, $info];
    }

    public function test_a_new_seal_verifies_without_reading_environment_or_logs(): void
    {
        [$root] = $this->fixture();
        File::put($root.'/build.log', 'new diagnostics after the build');
        ScreensSources::verify($root);
        $this->assertFileExists($root.'/'.ScreensSources::FILE);
    }

    public static function changed(): array
    {
        return array_map(static fn (string $path): array => [$path], ['app/main.tsx', 'dist/index.html', 'ssr.mjs', 'package-lock.json', 'dist/extra.css']);
    }

    #[DataProvider('changed')]
    public function test_changed_or_added_execution_inputs_refuse_without_resealing(string $path): void
    {
        [$root] = $this->fixture();
        $before = File::get($root.'/'.ScreensSources::FILE);
        File::put($root.'/'.$path, 'changed');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('source bytes changed');
            ScreensSources::verify($root);
        } finally {
            $this->assertSame($before, File::get($root.'/'.ScreensSources::FILE));
        }
    }

    public function test_an_existing_source_record_cannot_be_resealed(): void
    {
        [$root, $info] = $this->fixture();
        $before = File::get($root.'/'.ScreensSources::FILE);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('cannot be resealed');
            ScreensSources::record($root, $info);
        } finally {
            $this->assertSame($before, File::get($root.'/'.ScreensSources::FILE));
        }
    }

    public function test_a_changed_build_record_is_not_the_same_sealed_fixture(): void
    {
        [$root, $info] = $this->fixture();
        $info['key'] = 'different-fixture';
        File::put($root.'/.fixture.json', json_encode($info, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('build record');
        ScreensSources::verify($root);
    }
}
