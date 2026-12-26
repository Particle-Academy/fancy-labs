<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ScreensDriverExportsTest extends TestCase
{
    public function test_the_actual_driver_invokes_every_export_in_the_correct_consumer(): void
    {
        $root = storage_path('framework/testing/screens-dispatch-'.bin2hex(random_bytes(6)));
        $fixture = $root.'/fixture';
        foreach ([$fixture.'/adapter', $fixture.'/dist', $fixture.'/node_modules/@particle-academy/fancy-screens', $root.'/out'] as $dir) {
            File::ensureDirectoryExists($dir);
        }
        try {
            File::put($fixture.'/node_modules/@particle-academy/fancy-screens/package.json', '{"version":"0.0.0-fixture"}');
            File::put($fixture.'/dist/index.html', '<title>owned dispatch fixture</title>');
            $entry = 'import {dirname} from "node:path"; import {fileURLToPath} from "node:url"; '
                .'process.stdout.write(JSON.stringify({received_format:process.argv[2],root:dirname(fileURLToPath(import.meta.url))}));';
            File::put($fixture.'/ssr.mjs', $entry);
            File::put($fixture.'/adapter/ssr.mjs', $entry);
            File::put($root.'/playwright.mjs', 'export const chromium = {launch:async()=>{throw new Error("controlled dispatch stop");}};');
            $job = ['fixture' => $fixture, 'out' => $root.'/out', 'node' => config('lab.lanes.node'),
                'playwright' => $root.'/playwright.mjs', 'action_timeout_ms' => 2000, 'ssr_timeout_ms' => 2000,
                'diagnostic_limit' => 20, 'diagnostic_chars' => 1000, 'settle_frames' => 30, 'stable_frames' => 3, 'quiet_window_ms' => 750];
            File::put($root.'/job.json', json_encode($job, JSON_THROW_ON_ERROR));
            $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/screens/driver.mjs'),
                $root.'/job.json', $root.'/result.json'], $root, KitProcessEnv::make($root.'/unused.sqlite'), null, 20);
            $process->run();
            self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileExists($root.'/result.json');
            $result = json_decode(File::get($root.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertStringContainsString('controlled dispatch stop', implode(' ', $result['errors']));
            foreach (['ssr' => ['esm', $fixture], 'main_commonjs' => ['commonjs', $fixture],
                'fancy_adapter_esm' => ['adapter-esm', $fixture.'/adapter'],
                'fancy_adapter_commonjs' => ['adapter-commonjs', $fixture.'/adapter']] as $field => [$format, $dir]) {
                self::assertSame($format, $result['observations'][$field]['received_format'] ?? null, $field);
                self::assertSame(str_replace('\\', '/', realpath($dir)), str_replace('\\', '/', $result['observations'][$field]['root'] ?? ''), $field);
            }
            // This deliberately stops before browser work. It is a producer
            // dispatch fixture, never a passing lab result or candidate run.
            self::assertFalse($result['closed']);
        } finally {
            self::assertTrue((new SafePaths(storage_path('framework/testing')))->delete($root)['ok']);
        }
    }
}
