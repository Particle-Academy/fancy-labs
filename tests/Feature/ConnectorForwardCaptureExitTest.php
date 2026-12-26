<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ConnectorForward\ConnectorForwardRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Controlled real children: a driver that writes a complete, plausible capture
 * and then exits non-zero is a capture error. No candidate is installed.
 */
final class ConnectorForwardCaptureExitTest extends TestCase
{
    private string $root;

    private string $originalBase;

    private string $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/connector-forward-exits-'.bin2hex(random_bytes(5)));
        $this->fake = $this->root.'/lab';
        foreach (['lanes/connector-forward', 'resources/kit-site', 'host/vendor/composer', 'fixture'] as $dir) {
            File::ensureDirectoryExists($this->fake.'/'.$dir);
        }
        File::copy($this->originalBase.'/lanes/connector-forward/scenarios.json', $this->fake.'/lanes/connector-forward/scenarios.json');
        File::copy($this->originalBase.'/tests/Fixtures/connector-forward/run-good.json', $this->fake.'/historical.json');
        File::put($this->fake.'/resources/kit-site/record-classes.php', '<?php // controlled no-op recorder');
        File::put($this->fake.'/host/vendor/composer/installed.json', '{"packages":[]}');
        $this->app->setBasePath($this->fake);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.connector_forward.timeout' => 15]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** @return array<string, array{0:int, 1:int, 2:?string}> */
    public static function driverExits(): array
    {
        return ['failed Node' => [7, 0, 'js'], 'failed PHP' => [0, 7, 'php'], 'successful pair' => [0, 0, null]];
    }

    #[DataProvider('driverExits')]
    public function test_valid_json_does_not_hide_the_real_driver_exit(int $nodeExit, int $phpExit, ?string $failed): void
    {
        File::put($this->fake.'/lanes/connector-forward/drive.mjs', str_replace(['__DATA__', '__EXIT__'],
            [json_encode($this->fake.'/historical.json', JSON_THROW_ON_ERROR), (string) $nodeExit], <<<'JS'
import fs from 'node:fs';
const job=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
const historical=JSON.parse(fs.readFileSync(__DATA__,'utf8'));
fs.writeFileSync(job.out,JSON.stringify(historical.twins.js));
process.exit(__EXIT__);
JS));
        File::put($this->fake.'/lanes/connector-forward/drive.php', str_replace(['__DATA__', '__EXIT__'],
            [var_export($this->fake.'/historical.json', true), (string) $phpExit], <<<'PHP'
<?php
$job=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
$historical=json_decode(file_get_contents(__DATA__),true,flags:JSON_THROW_ON_ERROR);
file_put_contents($job['out'],json_encode($historical['twins']['php'],JSON_THROW_ON_ERROR));
exit(__EXIT__);
PHP));

        $run = (new ConnectorForwardRunner)->capture($this->fake.'/host', $this->fake.'/fixture', $this->root.'/run');

        $this->assertNotSame([], $run['twins']['js']['results']);
        $this->assertNotSame([], $run['twins']['php']['results']);
        if ($failed === null) {
            $this->assertSame([], $run['errors']);
        } else {
            $this->assertStringContainsString('exit 7', File::get($this->root.'/run/connector-forward-'.$failed.'.log'));
            $this->assertCount(1, $run['errors'], 'A failed real child must be recorded even after writing plausible JSON.');
            $this->assertStringContainsString($failed, $run['errors'][0]);
        }
        // The hosts' SQLite files are not left in the run directory.
        $this->assertSame([], glob($this->root.'/run/inbox-*.sqlite'));
    }
}
