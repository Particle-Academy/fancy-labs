<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelJobs\LaravelJobsChecks;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Real controlled child processes: plausible JSON must not hide a failed driver. */
final class LaravelJobsCaptureExitTest extends TestCase
{
    private string $root;

    private string $originalBase;

    private string $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/laravel-jobs-exits-'.bin2hex(random_bytes(5)));
        $this->fake = $this->root.'/lab';
        foreach (['resources/kit-site', 'lanes/laravel-jobs', 'lanes/sidecar/node', 'host/public', 'host/vendor/composer',
            'host/vendor/laravel/framework/src/Illuminate/Foundation/resources'] as $dir) {
            File::ensureDirectoryExists($this->fake.'/'.$dir);
        }
        File::copy($this->originalBase.'/tests/Fixtures/laravel-jobs/run-good.json', $this->fake.'/good.json');
        File::copy($this->originalBase.'/lanes/laravel-jobs/scenarios.json', $this->fake.'/lanes/laravel-jobs/scenarios.json');
        File::put($this->fake.'/resources/kit-site/record-classes.php', '<?php // no-op recorder in the controlled host');
        File::put($this->fake.'/host/vendor/composer/installed.json', '{"packages":[]}');
        File::put($this->fake.'/host/artisan', '<?php exit(0);');
        File::put($this->fake.'/host/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo $_SERVER['REQUEST_URI'] === '/up'
    ? '{"status":"up"}'
    : '{"data":[{"slug":"live-serve-security-officer"}]}';
PHP);
        $this->app->setBasePath($this->fake);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.lanes.node' => PHP_BINARY, 'lab.laravel_jobs.timeout' => 15]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function failedDrivers(): array
    {
        return ['client' => [7, 0, 'js'], 'in-process PHP' => [0, 7, 'php']];
    }

    #[DataProvider('failedDrivers')]
    public function test_nonzero_driver_fails_even_after_writing_a_complete_good_capture(int $clientExit, int $phpExit, string $leg): void
    {
        $run = $this->capture($clientExit, $phpExit);
        $judged = LaravelJobsChecks::evaluate($run);

        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(array_fill(0, 9, true), array_column($judged['steps'], 'pass'), 'The captured observations themselves are all good.');
        $this->assertStringContainsString('exit 7', File::get($this->root.'/run/laravel-jobs-'.$leg.'.log'));
        $this->assertSame(['capture'], array_column($judged['failures'], 'check'), 'A failed real child must prevent a clean verdict.');
    }

    public function test_successful_drivers_keep_the_good_capture_clean(): void
    {
        $run = $this->capture(0, 0);
        $this->assertSame([], LaravelJobsChecks::evaluate($run)['failures']);
    }

    public static function coverageExits(): array
    {
        return ['failed converter' => [7], 'successful converter' => [0]];
    }

    #[DataProvider('coverageExits')]
    public function test_coverage_file_from_a_failed_converter_cannot_credit_a_package(int $exit): void
    {
        File::ensureDirectoryExists($this->root.'/coverage-run/node-coverage');
        File::put($this->fake.'/lanes/sidecar/node/coverage.mjs', str_replace('__EXIT__', (string) $exit, <<<'PHP'
<?php
file_put_contents($argv[2], '{"files":1,"packages":["@particle-academy/job-board"],"scripts":1,"unmapped":[]}');
exit(__EXIT__);
PHP));
        // Exercise the real converter subprocess and its measured package result.
        // No candidate installation or Node dependency is needed for this boundary.
        $method = new ReflectionMethod(LaravelJobsRunner::class, 'nodeCoverage');
        if ($exit !== 0) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('coverage conversion failed (exit 7)');
        }
        $coverage = $method->invoke(new LaravelJobsRunner, $this->root.'/coverage-run', $this->fake);
        $written = json_decode(File::get($this->root.'/coverage-run/node-coverage.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $written['files'], 'The failed converter really left plausible output.');
        if ($exit === 0) {
            $this->assertSame(['@particle-academy/job-board'], $coverage['packages']);
        }
    }

    private function capture(int $clientExit, int $phpExit): array
    {
        $template = <<<'PHP'
<?php
$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$good = json_decode(file_get_contents(__DATA__), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($job['out'], json_encode($good[__LEG__], JSON_THROW_ON_ERROR));
fwrite(STDERR, 'controlled driver completion');
exit(__EXIT__);
PHP;
        foreach (['http' => ['drive.mjs', $clientExit], 'inproc' => ['drive.php', $phpExit]] as $leg => [$file, $exit]) {
            File::put($this->fake.'/lanes/laravel-jobs/'.$file, str_replace(
                ['__DATA__', '__LEG__', '__EXIT__'],
                [var_export($this->fake.'/good.json', true), var_export($leg, true), (string) $exit],
                $template,
            ));
        }

        return (new LaravelJobsRunner)->capture($this->fake.'/host', $this->root.'/run', npmBase: $this->fake);
    }
}
