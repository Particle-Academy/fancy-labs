<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\File;
use Prism\Mcp\Exceptions\TransportFailure;
use Prism\Mcp\Transport\HttpTransport;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PrismMcpRedirectTest extends TestCase
{
    private string $directory;

    private array $servers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/mcp-redirect-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->servers) as $server) {
                $server['process']->stop(2);
            }
            foreach ($this->servers as $server) {
                $this->assertFalse($server['process']->isRunning(), 'The owned server must stop.');
                $socket = @stream_socket_client('tcp://127.0.0.1:'.$server['port'], $code, $message, 0.2);
                $open = is_resource($socket);
                if ($open) {
                    fclose($socket);
                }
                $this->assertFalse($open, 'The owned loopback port must close.');
            }
        } finally {
            $root = realpath(storage_path('framework/testing'));
            $directory = realpath($this->directory);
            if ($root !== false && $directory !== false && ! is_link($directory)
                && str_starts_with($directory, $root.DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($directory);
            }
            parent::tearDown();
        }
    }

    private function startServer(string $name, ?string $target = null): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        if ($socket === false) {
            throw new RuntimeException('Cannot reserve the test loopback port.');
        }
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $log = $this->directory.'/'.$name.'.jsonl';
        $process = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, base_path('tests/Fixtures/mcp-redirect-router.php')], base_path(),
            ['FLABS_TEST_HTTP_LOG' => $log, 'FLABS_TEST_HTTP_TARGET' => $target ?? '']);
        $process->start();
        $server = ['process' => $process, 'port' => $port, 'url' => 'http://127.0.0.1:'.$port, 'log' => $log];
        $this->servers[] = $server;
        $deadline = microtime(true) + 10;
        do {
            if (! $process->isRunning()) {
                throw new RuntimeException('The owned test server exited: '.$process->getErrorOutput());
            }
            $ready = @file_get_contents($server['url'].'/health', false, stream_context_create(['http' => ['timeout' => 0.2]]));
            if ($ready === 'ready') {
                return $server;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('The owned test server did not become ready.');
    }

    private function requests(array $server): array
    {
        return ! is_file($server['log']) ? [] : array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($server['log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function test_a_custom_key_cannot_follow_a_redirect_to_another_origin(): void
    {
        $target = $this->startServer('target');
        $source = $this->startServer('source', $target['url']);
        $failure = null;
        try {
            (new HttpTransport(new Factory, $source['url'].'/cross', 'fixture'))->withHeaders(['X-Example-Key' => 'invented-key-canary'])->withTimeout(3)->send('{}');
        } catch (TransportFailure $error) {
            $failure = $error;
        }
        $this->assertSame([['path' => '/cross', 'key' => 'invented-key-canary']], $this->requests($source));
        $this->assertSame([], $this->requests($target), 'The other origin must receive neither a request nor its custom key.');
        $this->assertInstanceOf(TransportFailure::class, $failure);
    }

    public function test_a_same_origin_redirect_still_works_with_the_custom_key(): void
    {
        $target = $this->startServer('target');
        $source = $this->startServer('source', $target['url']);
        $body = null;
        $failure = null;
        try {
            $body = (new HttpTransport(new Factory, $source['url'].'/same', 'fixture'))->withHeaders(['X-Example-Key' => 'invented-key-canary'])->withTimeout(3)->send('{}');
        } catch (TransportFailure $error) {
            $failure = $error;
        }
        $this->assertNull($failure, 'An allowed same-origin redirect must remain available.');
        $this->assertSame(['received' => true], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame([['path' => '/same', 'key' => 'invented-key-canary'], ['path' => '/received', 'key' => 'invented-key-canary']], $this->requests($source));
        $this->assertSame([], $this->requests($target));
    }
}
