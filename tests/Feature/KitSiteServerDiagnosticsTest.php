<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real loopback PHP/SSR children; no application DB, package candidate or model. */
final class KitSiteServerDiagnosticsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-server-diagnostics-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.kit_site.root' => $this->root.'/runs', 'lab.kit_site.server_log_max_bytes' => 32768]);
    }

    protected function tearDown(): void
    {
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        } else {
            fwrite(STDERR, 'Retained native server fixture: '.$this->root.PHP_EOL);
        }
        parent::tearDown();
    }

    public function test_real_servers_keep_early_and_late_diagnostics_from_both_ssr_streams(): void
    {
        config(['lab.kit_site.server_log_write_attempts' => 7]);
        $server = $this->server();
        try {
            $origin = $server->start(['pages' => []], []);
        } finally {
            $logs = $server->stop();
        }
        self::assertSame(0, $logs['ssr_exit']);
        self::assertSame(7, $logs['php_log_meta']['write_attempts']);
        self::assertSame(7, $logs['ssr_log_meta']['write_attempts']);
        $this->assertPortsClosed($origin);
        foreach (['PHP_EARLY_SENTINEL', 'PHP_LATE_SENTINEL'] as $marker) {
            self::assertStringContainsString($marker, $logs['php_log']);
        }
        foreach (['SSR_OUT_EARLY_SENTINEL', 'SSR_OUT_LATE_SENTINEL', 'SSR_ERR_EARLY_SENTINEL', 'SSR_ERR_LATE_SENTINEL'] as $marker) {
            self::assertStringContainsString($marker, $logs['ssr_log']);
        }
    }

    public function test_over_limit_native_logs_keep_the_first_errors_with_a_bound_and_omission_record(): void
    {
        $limit = 1024;
        config(['lab.kit_site.server_log_max_bytes' => $limit]);
        $server = $this->server();
        try {
            $origin = $server->start(['pages' => []], []);
        } finally {
            $server->stop();
        }
        $this->assertPortsClosed($origin);
        foreach (['php', 'ssr'] as $name) {
            $path = $this->root.'/run/'.$name.'-server.log';
            self::assertFileExists($path);
            self::assertLessThanOrEqual($limit, strlen(File::get($path)), 'The saved log itself must respect the configured byte bound.');
            self::assertFileExists($path.'.meta.json');
            $meta = json_decode(File::get($path.'.meta.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($meta['truncated']);
            self::assertSame($limit, $meta['max_bytes']);
            self::assertGreaterThan(12000, $meta['seen_bytes']);
            self::assertGreaterThan(0, $meta['omitted_bytes']);
            self::assertSame(strlen(File::get($path)), $meta['file_bytes']);
        }
        self::assertStringContainsString('PHP_EARLY_SENTINEL', File::get($this->root.'/run/php-server.log'));
        self::assertStringContainsString('SSR_OUT_EARLY_SENTINEL', File::get($this->root.'/run/ssr-server.log'));
        self::assertStringContainsString('SSR_ERR_EARLY_SENTINEL', File::get($this->root.'/run/ssr-server.log'));
    }

    public function test_a_failed_start_keeps_its_first_ssr_error_and_stops_the_other_child(): void
    {
        $server = $this->server(fail: true);
        $error = null;
        try {
            $server->start(['pages' => []], []);
        } catch (RuntimeException $caught) {
            $error = $caught;
        } finally {
            $logs = $server->stop();
        }
        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame(17, $logs['ssr_exit']);
        $this->assertPortsClosed($server->origin());
        self::assertStringContainsString('ssr-server.log', $error->getMessage());
        self::assertStringContainsString('SSR_ERR_LATE_SENTINEL', $error->getMessage());
        self::assertLessThanOrEqual(1500 + 120, mb_strlen($error->getMessage(), 'UTF-8'));
        self::assertStringContainsString('SSR_ERR_EARLY_SENTINEL', $logs['ssr_log']);
    }

    public function test_the_whole_output_is_not_retained_in_symfony_buffers_after_collection(): void
    {
        config(['lab.kit_site.server_log_max_bytes' => 1024]);
        $server = $this->server(payload: 6 * 1024 * 1024);
        try {
            $origin = $server->start(['pages' => []], []);
        } finally {
            $logs = $server->stop();
        }
        self::assertSame(0, $logs['ssr_exit']);
        $this->assertPortsClosed($origin);
        // Inspect actual native-output storage, not a flag or a reported count.
        // Symfony's php://temp streams can spill to disk, so live heap alone
        // would miss the complete retained streams and the later full readback.
        foreach (['php', 'ssr'] as $name) {
            $process = (new \ReflectionProperty(KitSiteServer::class, $name))->getValue($server);
            self::assertInstanceOf(Process::class, $process);
            foreach (['stdout', 'stderr'] as $stream) {
                $buffer = (new \ReflectionProperty(Process::class, $stream))->getValue($process);
                $bytes = is_resource($buffer) ? (int) fstat($buffer)['size'] : 0;
                self::assertLessThanOrEqual(1024, $bytes, 'The owned server must not retain a whole 6 MiB stream in Symfony output storage.');
            }
        }
    }

    public function test_pumping_keeps_the_consumer_timeout_and_stops_the_child_before_returning(): void
    {
        $server = $this->server();
        $consumer = new Process([(string) config('lab.lanes.node'), '-e', 'setTimeout(()=>process.exit(0),1500)'],
            base_path(), KitProcessEnv::make($this->root.'/run/site.sqlite'), null, 0.3);
        $error = null;
        try {
            $origin = $server->start(['pages' => []], []);
            $server->run($consumer);
        } catch (ProcessTimedOutException $caught) {
            $error = $caught;
        } finally {
            $logs = $server->stop();
        }
        self::assertFalse($consumer->isRunning());
        self::assertSame(0, $logs['ssr_exit']);
        $this->assertPortsClosed($origin);
        self::assertInstanceOf(ProcessTimedOutException::class, $error, 'The adapter must enforce the consumer\'s original timeout, rather than waiting for the fixture fallback exit.');
    }

    public function test_a_slow_collection_poll_cannot_allow_a_consumer_to_finish_after_its_deadline(): void
    {
        config(['lab.kit_site.server_poll_ms' => 1000]);
        $server = new KitSiteServer('unused', $this->root.'/unused');
        $consumer = new Process([PHP_BINARY, '-r', 'usleep(500000);'], base_path(), null, null, 0.1);
        $error = null;
        try {
            $server->run($consumer);
        } catch (ProcessTimedOutException $caught) {
            $error = $caught;
        }
        self::assertFalse($consumer->isRunning());
        self::assertInstanceOf(ProcessTimedOutException::class, $error, 'A configurable slow poll must not turn an expired consumer into a normal exit.');
    }

    private function server(bool $fail = false, int $payload = 12000): KitSiteServer
    {
        $host = $this->root.'/host';
        foreach (['public', 'database', 'bootstrap/ssr', 'vendor/laravel/framework/src/Illuminate/Foundation/resources'] as $directory) {
            File::ensureDirectoryExists($host.'/'.$directory);
        }
        File::put($host.'/composer.lock', '{"packages":[]}');
        File::put($host.'/package.json', '{"type":"module"}');
        $database = new \PDO('sqlite:'.$host.'/database/template.sqlite');
        unset($database);
        $php = <<<'PHP'
<?php
$dir = getenv('KIT_SITE_DATA');
if (! is_file($dir.'/php-emitted')) {
    file_put_contents($dir.'/php-emitted', '1');
    file_put_contents('php://stderr', 'PHP_EARLY_SENTINEL'.str_repeat('p', __PAYLOAD__).'PHP_LATE_SENTINEL'.PHP_EOL);
}
header('Content-Type: text/plain');
echo 'ok';
PHP;
        File::put($host.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php', str_replace('__PAYLOAD__', (string) $payload, $php));
        $ssr = <<<'JS'
import http from 'node:http';
import fs from 'node:fs';
const port=Number(process.env.KIT_SITE_SSR_PORT);
fs.writeFileSync(process.env.KIT_SITE_DATA+'/fixture-ssr-port.txt',String(port));
process.stdout.write('SSR_OUT_EARLY_SENTINEL'+'o'.repeat(__PAYLOAD__)+'SSR_OUT_LATE_SENTINEL\n');
process.stderr.write('SSR_ERR_EARLY_SENTINEL'+'e'.repeat(__PAYLOAD__)+'SSR_ERR_LATE_SENTINEL\n');
if (__FAIL__) process.exit(17);
const server=http.createServer((request,response)=>{
  response.end('ok');
  if(request.url==='/shutdown')setTimeout(()=>server.close(()=>process.exit(0)),10);
});
server.listen(port,'127.0.0.1');
JS;
        File::put($host.'/bootstrap/ssr/ssr.js', str_replace(['__FAIL__', '__PAYLOAD__'], [$fail ? 'true' : 'false', (string) $payload], $ssr));

        return new KitSiteServer($host, $this->root.'/run');
    }

    private function assertPortsClosed(string $origin): void
    {
        $ports = [(int) parse_url($origin, PHP_URL_PORT), (int) File::get($this->root.'/run/fixture-ssr-port.txt')];
        foreach ($ports as $port) {
            self::assertGreaterThan(0, $port);
            $probe = new Process([(string) config('lab.lanes.node'), '-e',
                'const s=require("node:net").connect({host:"127.0.0.1",port:Number(process.argv[1])});s.on("connect",()=>{s.destroy();process.exit(1)});s.on("error",e=>process.exit(e.code==="ECONNREFUSED"?0:2));s.setTimeout(2000,()=>process.exit(3));', (string) $port],
                base_path(), KitProcessEnv::make($this->root.'/run/site.sqlite'), null, 5);
            $probe->run();
            self::assertSame(0, $probe->getExitCode(), 'Owned loopback ports must close after success or failure: '.$probe->getErrorOutput());
        }
        self::assertSame([], glob($this->root.'/runs/servers/*.json') ?: []);
    }
}
