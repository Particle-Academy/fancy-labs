<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\GitAdapter\GitAdapterRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Controlled real children and the real loopback TLS server; no adapter install. */
final class GitAdapterCaptureExitTest extends TestCase
{
    private string $root;

    private string $originalBase;

    private string $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/git-adapter-exits-'.bin2hex(random_bytes(5)));
        $this->fake = $this->root.'/lab';
        foreach (['lanes/git-adapter', 'lanes/sidecar/node', 'resources/kit-site', 'host/vendor/composer', 'fixture'] as $dir) {
            File::ensureDirectoryExists($this->fake.'/'.$dir);
        }
        foreach (['fake-provider.mjs', 'scenarios.json'] as $file) {
            File::copy($this->originalBase.'/lanes/git-adapter/'.$file, $this->fake.'/lanes/git-adapter/'.$file);
        }
        File::copy($this->originalBase.'/tests/Fixtures/git-adapter/run-github-good.json', $this->fake.'/historical.json');
        File::put($this->fake.'/resources/kit-site/record-classes.php', '<?php // controlled no-op recorder');
        File::put($this->fake.'/host/vendor/composer/installed.json', '{"packages":[]}');
        $this->app->setBasePath($this->fake);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.git_adapter.timeout' => 15]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function driverExits(): array
    {
        return ['failed Node' => [7, 0, 'js'], 'failed PHP' => [0, 7, 'php'], 'successful pair' => [0, 0, null]];
    }

    #[DataProvider('driverExits')]
    public function test_valid_json_does_not_hide_the_real_driver_exit(int $nodeExit, int $phpExit, ?string $failed): void
    {
        File::put($this->fake.'/lanes/git-adapter/drive.mjs', str_replace(['__DATA__', '__EXIT__'],
            [json_encode($this->fake.'/historical.json', JSON_THROW_ON_ERROR), (string) $nodeExit], <<<'JS'
import fs from 'node:fs';
const job=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
const historical=JSON.parse(fs.readFileSync(__DATA__,'utf8'));
fs.writeFileSync(job.out,JSON.stringify(historical.twins.js));
process.exit(__EXIT__);
JS));
        File::put($this->fake.'/lanes/git-adapter/drive.php', str_replace(['__DATA__', '__EXIT__'],
            [var_export($this->fake.'/historical.json', true), (string) $phpExit], <<<'PHP'
<?php
$job=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
$historical=json_decode(file_get_contents(__DATA__),true,flags:JSON_THROW_ON_ERROR);
file_put_contents($job['out'],json_encode($historical['twins']['php'],JSON_THROW_ON_ERROR));
exit(__EXIT__);
PHP));
        $run = (new GitAdapterRunner)->capture('github', $this->fake.'/host', $this->fake.'/fixture', $this->root.'/run');
        $this->assertNotSame([], $run['twins']['js']['results']);
        $this->assertNotSame([], $run['twins']['php']['results']);
        if ($failed === null) {
            $this->assertSame([], $run['errors']);
        } else {
            $this->assertStringContainsString('exit 7', File::get($this->root.'/run/git-adapter-'.$failed.'.log'));
            $this->assertCount(1, $run['errors'], 'A failed real child must be recorded even after writing plausible JSON.');
            $this->assertStringContainsString($failed, $run['errors'][0]);
        }
    }

    public static function coverageExits(): array
    {
        return ['failed converter' => [7], 'successful converter' => [0]];
    }

    public function test_actual_capture_records_the_document_version_that_the_children_receive(): void
    {
        File::put($this->fake.'/lanes/git-adapter/drive.mjs', <<<'JS'
import fs from 'node:fs';
const job=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
fs.writeFileSync(job.out,JSON.stringify({results:{},versions:{},errors:[]}));
JS);
        File::put($this->fake.'/lanes/git-adapter/drive.php', <<<'PHP'
<?php
$job=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
file_put_contents($job['out'],json_encode(['results'=>[],'versions'=>[],'errors'=>[]],JSON_THROW_ON_ERROR));
PHP);
        $run = (new GitAdapterRunner)->capture('github', $this->fake.'/host', $this->fake.'/fixture', $this->root.'/run');
        $document = json_decode(File::get($this->fake.'/lanes/git-adapter/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $run['errors']);
        $this->assertSame($document['version'], $run['scenario_version'] ?? null, 'A new capture must not silently fall back to legacy criteria.');
    }

    #[DataProvider('coverageExits')]
    public function test_failed_real_coverage_converter_cannot_credit_the_adapter(int $exit): void
    {
        File::ensureDirectoryExists($this->root.'/coverage/node-coverage');
        File::put($this->fake.'/lanes/sidecar/node/coverage.mjs', str_replace('__EXIT__', (string) $exit, <<<'JS'
import fs from 'node:fs';
fs.writeFileSync(process.argv[3],JSON.stringify({files:1,packages:['@particle-academy/fancy-git-github'],scripts:1,unmapped:[]}));
process.exit(__EXIT__);
JS));
        $method = new ReflectionMethod(GitAdapterRunner::class, 'nodeCoverage');
        if ($exit !== 0) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('coverage conversion failed (exit 7)');
        }
        $coverage = $method->invoke(new GitAdapterRunner, $this->root.'/coverage');
        $written = json_decode(File::get($this->root.'/coverage/node-coverage.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $written['files']);
        if ($exit === 0) {
            $this->assertSame(['@particle-academy/fancy-git-github'], $coverage['packages']);
        }
    }
}
