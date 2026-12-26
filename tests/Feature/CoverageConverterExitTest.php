<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ConnectorForward\ConnectorForwardRunner;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\GitAdapter\GitAdapterRunner;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\Sidecar\SidecarRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** Real converters writing plausible output before exiting; no candidate installs. */
final class CoverageConverterExitTest extends TestCase
{
    private string $root;

    private string $originalBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/coverage-exits-'.bin2hex(random_bytes(5)));
        foreach (['lanes/sidecar/node', 'lanes/passkeys', 'lanes/node/kit-site', 'run/node-coverage'] as $dir) {
            File::ensureDirectoryExists($this->root.'/'.$dir);
        }
        $this->app->setBasePath($this->root);
        config(['lab.certify.candidates' => $this->root.'/empty-candidates.json']);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function converters(): array
    {
        $runners = [SidecarRunner::class, PasskeysRunner::class, CoworkRunner::class, HttpGuardRunner::class,
            GitAdapterRunner::class, LaravelJobsRunner::class, ConnectorForwardRunner::class, 'ssr', 'relay'];
        $cases = [];
        foreach ($runners as $runner) {
            foreach ([0, 7] as $exit) {
                $cases[$runner.' exit '.$exit] = [$runner, $exit];
            }
        }

        return $cases;
    }

    #[DataProvider('converters')]
    public function test_failed_conversion_stops_the_lane_and_retains_its_real_exit(string $runner, int $exit): void
    {
        $script = str_replace('__EXIT__', (string) $exit, <<<'JS'
import fs from 'node:fs';
fs.writeFileSync(process.argv[3],JSON.stringify({files:1,packages:['@particle-academy/measured'],scripts:2,unmapped:[]}));
console.error('controlled converter diagnostic');
process.exit(__EXIT__);
JS);
        foreach (['lanes/sidecar/node/coverage.mjs', 'lanes/passkeys/node-coverage.mjs', 'lanes/node/kit-site/ssr-coverage.mjs'] as $file) {
            File::put($this->root.'/'.$file, $script);
        }
        $what = in_array($runner, ['ssr', 'relay'], true) ? $runner : 'node';
        $out = $this->root.'/run/'.$what.'-coverage.json';
        $caught = null;
        $coverage = null;
        try {
            if (in_array($runner, ['ssr', 'relay'], true)) {
                $coverage = KitSiteRunner::nodeCoverage($this->root.'/run/'.$what.'-coverage', $out, $what);
            } else {
                $args = [$this->root.'/run'];
                if ($runner === LaravelJobsRunner::class) {
                    $args[] = $this->root;
                }
                $coverage = (new ReflectionMethod($runner, 'nodeCoverage'))->invoke(new $runner, ...$args);
            }
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertSame(1, json_decode(File::get($out), true, flags: JSON_THROW_ON_ERROR)['files']);
        if ($exit === 0) {
            $this->assertNull($caught);
            $this->assertSame(['@particle-academy/measured'], $coverage['packages']);
            $this->assertSame(2, $coverage['scripts']);
        } else {
            $this->assertNotNull($caught, 'A converter failure must stop the lane even if other coverage can credit the same package.');
            $this->assertStringContainsString('exit 7', $caught->getMessage());
            $this->assertStringContainsString('controlled converter diagnostic', $caught->getMessage());
        }
        $log = $this->root.'/run/'.$what.'-coverage.log';
        $this->assertFileExists($log, 'Retain exit evidence instead of inferring success from JSON.');
        $this->assertStringStartsWith('exit '.$exit."\n", File::get($log));
        $this->assertStringContainsString('controlled converter diagnostic', File::get($log));
    }
}
