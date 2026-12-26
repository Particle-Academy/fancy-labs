<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensChecks;
use App\Lab\Screens\ScreensPackages;
use App\Lab\Screens\ScreensRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ScreensRunnerTest extends TestCase
{
    public static function unsafeRoots(): array
    {
        return array_map(static fn (mixed $root): array => [$root], [null, false, 17, '', ' ', 'relative/screens', '.', '..', '/', 'C:/', 'C:relative', '/tmp/../screens', "bad\0root"]);
    }

    #[DataProvider('unsafeRoots')]
    public function test_an_unsafe_fixture_root_refuses_before_creating_any_directory(mixed $root): void
    {
        config(['lab.screens.root' => $root]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The screens root');
        ScreensPackages::config();
    }

    public function test_a_private_absolute_root_can_be_configured_before_it_exists(): void
    {
        $root = storage_path('framework/testing/screens-config-'.bin2hex(random_bytes(6)));
        config(['lab.screens.root' => $root]);
        $this->assertSame($root, ScreensPackages::config()['root']);
        $this->assertDirectoryDoesNotExist($root);
    }

    public function test_a_fixture_root_cannot_descend_through_an_existing_file(): void
    {
        $file = storage_path('framework/testing/screens-root-file-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists(dirname($file));
        File::put($file, 'preserved');
        config(['lab.screens.root' => $file.'/child']);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('The screens root cannot pass through');
            ScreensPackages::config();
        } finally {
            $this->assertSame('preserved', File::get($file));
            File::delete($file);
        }
    }

    public function test_a_fixture_root_cannot_descend_through_a_directory_link(): void
    {
        $parent = storage_path('framework/testing/screens-root-link-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($parent.'/outside');
        File::put($parent.'/outside/sentinel.txt', 'preserved');
        $link = $parent.'/linked';
        (new Process([(string) config('lab.lanes.node'), '-e', 'require("node:fs").symlinkSync(process.argv[1],process.argv[2],"junction")', $parent.'/outside', $link]))->mustRun();
        config(['lab.screens.root' => $link.'/not-created']);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('The screens root cannot pass through');
            ScreensPackages::config();
        } finally {
            $this->assertSame('preserved', File::get($parent.'/outside/sentinel.txt'));
            $this->assertDirectoryDoesNotExist($parent.'/outside/not-created');
            $removed = PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
            if (! $removed) {
                throw new \RuntimeException('The private test link could not be removed; keep its parent.');
            }
            File::deleteDirectory($parent);
        }
    }

    public function test_unbounded_or_inconsistent_driver_limits_refuse_before_launch(): void
    {
        foreach (['timeout', 'action_timeout_ms', 'ssr_timeout_ms', 'diagnostic_limit', 'diagnostic_chars', 'settle_frames', 'stable_frames', 'quiet_window_ms'] as $key) {
            $before = config('lab.screens');
            config(['lab.screens.'.$key => 0]);
            try {
                ScreensPackages::config();
                $this->fail('A zero limit must refuse: '.$key);
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('positive integer', $error->getMessage());
            } finally {
                config(['lab.screens' => $before]);
            }
        }
        config(['lab.screens.stable_frames' => 31, 'lab.screens.settle_frames' => 30]);
        $this->expectException(\RuntimeException::class);
        ScreensPackages::config();
    }

    public function test_a_good_looking_native_result_cannot_hide_a_nonzero_driver_exit(): void
    {
        $this->assertTrue(class_exists(ScreensRunner::class), 'The screens runner is missing.');
        $root = storage_path('framework/testing/screens-exit-'.bin2hex(random_bytes(6)));
        $runner = new class extends ScreensRunner
        {
            protected function driverCommand(string $job, string $output): array
            {
                return [PHP_BINARY, '-r', 'file_put_contents($argv[1], $argv[2]); exit(7);', $output, json_encode(ScreensBenchmarkTest::observed())];
            }
        };
        try {
            $driver = $runner->execute($root.'/fixture', $root.'/run');
            $this->assertContains('The screens driver exited 7.', $driver['errors']);
            $this->assertContains('no-errors', array_column(ScreensChecks::evaluate($driver)['failures'], 'check'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_a_missing_source_proof_never_earns_candidate_credit_from_the_browser_name_alone(): void
    {
        $this->assertTrue(class_exists(ScreensRunner::class), 'The screens runner is missing.');
        $out = (new ScreensRunner)->judge(ScreensBenchmarkTest::observed(), ['dir' => storage_path('framework/testing/no-screens-runtime')]);
        $this->assertSame([], $out['used_packages']);
        $this->assertContains('coverage', array_column($out['failures'], 'check'));
    }
}
