<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** The real wrapper must exercise its selected ESM/CJS main or adapter export. */
final class ScreensSsrExportsTest extends TestCase
{
    public static function formats(): array
    {
        return [['esm'], ['commonjs'], ['adapter-esm'], ['adapter-commonjs']];
    }

    #[DataProvider('formats')]
    public function test_the_selected_export_is_rendered_and_its_failure_cannot_be_bypassed(string $format): void
    {
        $root = storage_path('framework/testing/screens-export-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root);
        try {
            foreach (['react', 'react-dom'] as $name) {
                File::copyDirectory(base_path('node_modules/'.$name), $root.'/node_modules/'.$name);
            }
            foreach (['ssr.mjs', 'dependency-guard.mjs'] as $name) {
                File::copy(base_path('lanes/screens/'.$name), $root.'/'.$name);
            }
            File::put($root.'/package.json', '{"private":true,"type":"module"}');
            $package = $root.'/node_modules/@particle-academy/fancy-screens';
            File::ensureDirectoryExists($package);
            File::put($package.'/package.json', json_encode(['name' => '@particle-academy/fancy-screens', 'type' => 'module',
                'exports' => ['.' => ['import' => './index.js', 'require' => './index.cjs'],
                    './react-fancy' => ['import' => './adapter.js', 'require' => './adapter.cjs']]], JSON_THROW_ON_ERROR));
            $main = 'Object.assign(({children}) => React.createElement("div", {"data-fancy-screens-screen":""}, children), {System:React.Fragment})';
            $adapter = '({active,children}) => React.createElement("section", {"data-screen-active":String(active)}, children)';
            foreach (['index.js' => 'import React from "react"; export const Screen = '.$main.';',
                'index.cjs' => 'const React = require("react"); exports.Screen = '.$main.';',
                'adapter.js' => 'import React from "react"; export const FauxClientScreenThumbnail = '.$adapter.';',
                'adapter.cjs' => 'const React = require("react"); exports.FauxClientScreenThumbnail = '.$adapter.';'] as $name => $code) {
                File::put($package.'/'.$name, $code);
            }
            $make = static fn (): Process => new Process([(string) config('lab.lanes.node'), $root.'/ssr.mjs', $format], $root,
                KitProcessEnv::make($root.'/unused.sqlite'), null, 30);
            $positive = $make();
            $positive->run();
            self::assertSame(0, $positive->getExitCode(), $positive->getErrorOutput().$positive->getOutput());
            $expected = str_starts_with($format, 'adapter-') ? ['text' => 'Adapter content', 'active' => true, 'errors' => []]
                : ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []];
            self::assertSame($expected, json_decode($positive->getOutput(), true, flags: JSON_THROW_ON_ERROR));
            $selected = match ($format) {
                'esm' => 'index.js', 'commonjs' => 'index.cjs', 'adapter-esm' => 'adapter.js', 'adapter-commonjs' => 'adapter.cjs',
            };
            File::append($package.'/'.$selected, 'throw new Error("selected export sentinel");');
            $negative = $make();
            $negative->run();
            self::assertNotSame(0, $negative->getExitCode(), 'The selected broken export was never exercised.');
            self::assertStringContainsString('selected export sentinel', $negative->getOutput().$negative->getErrorOutput());
        } finally {
            self::assertTrue((new SafePaths(storage_path('framework/testing')))->delete($root)['ok']);
        }
    }
}
