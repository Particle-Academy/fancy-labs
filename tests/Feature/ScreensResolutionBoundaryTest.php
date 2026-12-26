<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real Node and Vite must not borrow undeclared packages from an ancestor. */
final class ScreensResolutionBoundaryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/screens-resolution-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/node_modules/lab-parent-only');
        File::put($this->root.'/node_modules/lab-parent-only/package.json', '{"name":"lab-parent-only","version":"1.0.0","main":"index.cjs"}');
        File::put($this->root.'/node_modules/lab-parent-only/index.cjs', 'exports.leak = "parent package";');
        File::ensureDirectoryExists($this->root.'/consumer/app');
        File::put($this->root.'/consumer/package.json', '{"private":true,"type":"module"}');
    }

    protected function tearDown(): void
    {
        self::assertTrue((new SafePaths(storage_path('framework/testing')))->delete($this->root)['ok']);
        parent::tearDown();
    }

    public static function moduleFormats(): array
    {
        return [['esm'], ['commonjs']];
    }

    #[DataProvider('moduleFormats')]
    public function test_the_real_ssr_entry_refuses_a_parent_only_dependency(string $format): void
    {
        $dir = $this->root.'/consumer';
        foreach (['react', 'react-dom'] as $name) {
            File::copyDirectory(base_path('node_modules/'.$name), $dir.'/node_modules/'.$name);
        }
        foreach (['ssr.mjs', 'dependency-guard.mjs'] as $name) {
            if (is_file(base_path('lanes/screens/'.$name))) {
                File::copy(base_path('lanes/screens/'.$name), $dir.'/'.$name);
            }
        }
        $package = $dir.'/node_modules/@particle-academy/fancy-screens';
        File::ensureDirectoryExists($package);
        File::put($package.'/package.json', '{"name":"@particle-academy/fancy-screens","version":"0.0.0-fixture","type":"module","exports":{".":{"import":"./index.js","require":"./index.cjs"}}}');
        $esm = 'import React from "react"; '.($format === 'esm' ? 'import "lab-parent-only"; ' : '')
            .'export const Screen = Object.assign(({children}) => React.createElement("div", {"data-fancy-screens-screen":""}, children), {System:React.Fragment});';
        $cjs = 'const React = require("react"); '.($format === 'commonjs' ? 'require("lab-parent-only"); ' : '')
            .'exports.Screen = Object.assign(({children}) => React.createElement("div", {"data-fancy-screens-screen":""}, children), {System:React.Fragment});';
        File::put($package.'/index.js', $esm);
        File::put($package.'/index.cjs', $cjs);
        File::copyDirectory($this->root.'/node_modules/lab-parent-only', $dir.'/node_modules/lab-parent-only');
        $positive = new Process([(string) config('lab.lanes.node'), $dir.'/ssr.mjs', $format], $dir,
            KitProcessEnv::make($this->root.'/unused.sqlite'), null, 30);
        $positive->run();
        self::assertSame(0, $positive->getExitCode(), 'An actually installed dependency must remain usable: '.$positive->getOutput().$positive->getErrorOutput());
        self::assertTrue((new SafePaths($this->root))->delete($dir.'/node_modules/lab-parent-only')['ok']);
        $process = new Process([(string) config('lab.lanes.node'), $dir.'/ssr.mjs', $format], $dir,
            KitProcessEnv::make($this->root.'/unused.sqlite'), null, 30);
        $process->run();
        self::assertNotSame(0, $process->getExitCode(), 'The real SSR entry borrowed the parent-only package: '.$process->getOutput());
        self::assertStringContainsString('outside', $process->getOutput().$process->getErrorOutput());
    }

    public function test_the_real_vite_build_refuses_a_parent_only_dependency(): void
    {
        $dir = $this->root.'/consumer';
        File::put($dir.'/app/index.html', '<div id="root"></div><script type="module" src="/entry.js"></script>');
        File::put($dir.'/app/entry.js', 'import {leak} from "lab-parent-only"; document.querySelector("#root").textContent=leak;');
        File::copyDirectory($this->root.'/node_modules/lab-parent-only', $dir.'/node_modules/lab-parent-only');
        $positive = new Process([(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build',
            '--config', base_path('lanes/screens/vite.config.mjs')], $dir, KitProcessEnv::make($this->root.'/unused.sqlite', [
                'SCREENS_APP_ROOT' => $dir.'/app', 'SCREENS_OUT' => $dir.'/dist',
            ]), null, 30);
        $positive->run();
        self::assertSame(0, $positive->getExitCode(), 'An actually installed dependency must build: '.$positive->getErrorOutput());
        self::assertTrue((new SafePaths($this->root))->delete($dir.'/node_modules/lab-parent-only')['ok']);
        $process = new Process([(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build',
            '--config', base_path('lanes/screens/vite.config.mjs')], $dir, KitProcessEnv::make($this->root.'/unused.sqlite', [
                'SCREENS_APP_ROOT' => $dir.'/app', 'SCREENS_OUT' => $dir.'/dist',
            ]), null, 30);
        $process->run();
        self::assertNotSame(0, $process->getExitCode(), 'The real Vite build borrowed a package not installed in this consumer.');
        self::assertStringContainsString('outside', $process->getOutput().$process->getErrorOutput());
    }
}
