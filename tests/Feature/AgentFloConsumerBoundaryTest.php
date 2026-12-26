<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use LabAgentFlo\Consumer;
use RuntimeException;
use Tests\TestCase;

final class AgentFloConsumerBoundaryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/flo-kernel-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        $file = base_path('lanes/agent-flo/host/Consumer.php');
        if (is_file($file)) {
            require_once $file;
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_consumer_can_only_open_its_private_physical_sqlite_file(): void
    {
        $this->assertTrue(class_exists(Consumer::class), 'The independent agent-flo consumer is missing.');
        $database = Consumer::database($this->root);
        $this->assertSame(str_replace('\\', '/', realpath($this->root)).'/consumer.sqlite', str_replace('\\', '/', $database));
        $this->assertFileExists($database);
        $this->assertSame(0, filesize($database));
    }

    public function test_missing_or_non_filesystem_runtime_roots_refuse(): void
    {
        $this->assertTrue(class_exists(Consumer::class), 'The independent agent-flo consumer is missing.');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('independent runtime directory');
        Consumer::database('pgsql:host=not-a-file');
    }

    public function test_the_consumer_configuration_cannot_inherit_a_server_connection_or_provider(): void
    {
        $this->assertTrue(class_exists(Consumer::class), 'The independent agent-flo consumer is missing.');
        $config = Consumer::configuration($this->root, 12);
        $this->assertSame('sqlite', $config['database']['default']);
        $this->assertSame(['sqlite'], array_keys($config['database']['connections']));
        $this->assertSame('array', $config['cache']['default']);
        $this->assertSame('sync', $config['queue']['default']);
        $this->assertSame('agent-flo-script', $config['prism-harness']['agent']['provider']);
        $this->assertSame('lab-scripted', $config['prism-harness']['agent']['model']);
        $this->assertSame(['ops_agent'], $config['prism-harness']['agent']['modes']['assistant']['requires_approval']);
        $this->assertFalse($config['agent-flo']['dangerously_disable_approvals']);
        $this->assertSame([], $config['prism-harness']['context']);
    }
}
