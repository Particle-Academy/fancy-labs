<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancySeoChecks;
use App\Lab\LaravelHost\LaravelHostRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Tests\TestCase;

/** Controlled real children and loopback hosts: no candidate installation. */
final class LaravelHostCaptureExitTest extends TestCase
{
    private string $root;

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = base_path();
        $this->root = storage_path('framework/testing/laravel-host-exits-'.bin2hex(random_bytes(5)));
        foreach (['resources/kit-site', 'lanes/laravel-host/fancy-seo', 'lanes/laravel-host/fancy-live', 'host/public', 'host/vendor/composer',
            'host/vendor/laravel/framework/src/Illuminate/Foundation/resources'] as $dir) {
            File::ensureDirectoryExists($this->root.'/'.$dir);
        }
        foreach (['fancy-seo', 'fancy-live'] as $lane) {
            File::copy($this->original.'/lanes/laravel-host/'.$lane.'/scenarios.json', $this->root.'/lanes/laravel-host/'.$lane.'/scenarios.json');
            File::copy($this->original.'/tests/Fixtures/laravel-host/'.$lane.'/run-good.json', $this->root.'/'.$lane.'-good.json');
        }
        File::copy($this->original.'/lanes/laravel-host/fancy-live/aux-server.php', $this->root.'/lanes/laravel-host/fancy-live/aux-server.php');
        File::put($this->root.'/resources/kit-site/record-classes.php', '<?php // controlled recorder');
        File::put($this->root.'/host/vendor/composer/installed.json', '{"packages":[]}');
        File::put($this->root.'/host/artisan', '<?php exit(0);');
        $markers = [];
        foreach (['fancy-seo', 'fancy-live'] as $lane) {
            $doc = json_decode(File::get($this->root.'/lanes/laravel-host/'.$lane.'/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);
            $markers[] = $doc['visible']['contains'];
        }
        File::put($this->root.'/host/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
            '<?php echo $_SERVER["REQUEST_URI"] === "/up" ? \'{"status":"up"}\' : '.var_export(implode(' ', $markers), true).';');
        $this->app->setBasePath($this->root);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.laravel_host.timeout' => 10]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->original);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function exits(): array
    {
        return ['failed live' => [7, 0], 'failed in-process' => [0, 7], 'successful pair' => [0, 0]];
    }

    #[DataProvider('exits')]
    public function test_plausible_json_does_not_hide_a_real_child_failure(int $liveExit, int $inprocExit): void
    {
        $this->drivers('fancy-seo', $liveExit, $inprocExit);
        $run = (new LaravelHostRunner)->capture('fancy-seo', $this->root.'/host', $this->root.'/run');
        $this->assertNotEmpty($run['live']);
        $this->assertNotEmpty($run['inproc']);
        $this->assertCount($liveExit === 0 && $inprocExit === 0 ? 0 : 1, $run['errors']);
        $judged = FancySeoChecks::evaluate($run);
        if ($liveExit === 0 && $inprocExit === 0) {
            $this->assertSame([], $judged['failures']);
        } else {
            $this->assertNotEmpty($judged['failures']);
            $this->assertStringContainsString('exit 7', $run['errors'][0]);
        }
        $this->assertStringStartsWith('exit '.$liveExit."\n", File::get($this->root.'/run/laravel-host-live.log'));
        $this->assertStringStartsWith('exit '.$inprocExit."\n", File::get($this->root.'/run/laravel-host-php.log'));
    }

    public function test_in_process_timeout_does_not_leave_the_fake_pusher_server_running(): void
    {
        $this->drivers('fancy-live', 0, 0, true);
        config(['lab.laravel_host.timeout' => 1]);
        $aux = null;
        $caught = null;
        try {
            (new LaravelHostRunner)->capture('fancy-live', $this->root.'/host', $this->root.'/run', static function (string $message) use (&$aux): void {
                if (preg_match('#auxiliary server on http://127\.0\.0\.1:(\d+)#', $message, $m)) {
                    $aux = (int) $m[1];
                }
            });
        } catch (ProcessTimedOutException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'The controlled child must really time out.');
        $this->assertNotNull($aux, 'The real auxiliary server must have started.');
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$aux, $errno, $error, 0.2);
        if (is_resource($socket)) {
            fclose($socket);
        }
        $this->assertFalse($socket, 'A failed run must not leave its auxiliary server listening.');
    }

    private function drivers(string $lane, int $liveExit, int $inprocExit, bool $delay = false): void
    {
        foreach (['live' => $liveExit, 'drive' => $inprocExit] as $file => $exit) {
            $leg = $file === 'live' ? 'live' : 'inproc';
            File::put($this->root.'/lanes/laravel-host/'.$lane.'/'.$file.'.php', str_replace(
                ['__DATA__', '__LEG__', '__EXIT__', '__DELAY__'],
                [var_export($this->root.'/'.$lane.'-good.json', true), var_export($leg, true), (string) $exit, $delay && $file === 'drive' ? 'sleep(3);' : ''], <<<'PHP'
<?php
$job=json_decode(file_get_contents($argv[1]),true,flags:JSON_THROW_ON_ERROR);
$good=json_decode(file_get_contents(__DATA__),true,flags:JSON_THROW_ON_ERROR);
$output=json_encode($good[__LEG__],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
if(isset($job['base']))$output=str_replace($good['base'],$job['base'],$output);
file_put_contents($job['out'],$output);
__DELAY__
exit(__EXIT__);
PHP));
        }
    }
}
