<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentFlo\AgentFloHost;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use Illuminate\Support\Facades\File;
use LabAgentFlo\NativeCapture;
use Tests\TestCase;

final class AgentFloHostTest extends TestCase
{
    public function test_failed_dependency_builds_keep_unique_logs_without_blocking_the_next_attempt(): void
    {
        $root = storage_path('framework/testing/agent-flo-failed-build-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/candidate');
        File::put($root.'/candidate/composer.json', json_encode(['name' => AgentFloHost::NAME], JSON_THROW_ON_ERROR));
        $host = new class($root) extends AgentFloHost
        {
            public int $attempts = 0;

            protected function candidateRecord(): array
            {
                return ['name' => self::NAME, 'version' => '0.2.0', 'commit' => str_repeat('a', 40),
                    'path' => $this->root().'/candidate'];
            }

            protected function resolveDependencies(string $tmp): void
            {
                $this->attempts++;
                File::put($tmp.'/build.log', 'registry failure attempt '.$this->attempts);
                throw new KitHostBuildFailed('agent-flo isolated dependencies', $tmp.'/build.log', 'Registry unavailable.');
            }
        };
        try {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $error = null;
                try {
                    $host->ensure();
                } catch (\Throwable $caught) {
                    $error = $caught;
                }
                $this->assertInstanceOf(KitHostBuildFailed::class, $error);
                $this->assertFileExists($error->log);
                $this->assertSame('registry failure attempt '.$attempt, File::get($error->log));
                $this->assertStringContainsString('.failed-', dirname($error->log));
                $this->assertSame([], glob($root.'/hosts/*.building'));
            }
            $this->assertSame(2, $host->attempts);
            $this->assertCount(2, glob($root.'/hosts/*.failed-*'));
            $this->assertSame([], glob($root.'/hosts/input-*.json'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_consumer_resolves_an_exact_independent_candidate_with_the_security_floors(): void
    {
        $this->assertTrue(class_exists(AgentFloHost::class), 'The isolated agent-flo host is missing.');
        $record = ['name' => 'particle-academy/agent-flo', 'version' => '0.1.0',
            'commit' => str_repeat('a', 40), 'path' => '/private/selected', 'files' => ['composer.json' => str_repeat('b', 64)]];
        $package = ['name' => $record['name'], 'require' => ['php' => '^8.4'],
            'autoload' => ['psr-4' => ['AgentFlo\\' => 'src/']]];
        $manifest = AgentFloHost::manifest($record, $package);
        $this->assertSame('0.1.0', $manifest['require']['particle-academy/agent-flo']);
        $this->assertSame('>=0.156.4 <1.0', $manifest['require']['particle-academy/prism']);
        $this->assertSame('>=0.26.12 <1.0', $manifest['require']['particle-academy/prism-harness']);
        $resolved = $manifest['repositories'][0]['package'];
        $this->assertSame($record['commit'], $resolved['dist']['reference']);
        $this->assertSame($record['path'], $resolved['dist']['url']);
        $this->assertFalse($resolved['transport-options']['symlink']);
        $this->assertArrayNotHasKey('source', $resolved);
        $this->assertSame(['LabAgentFlo\\' => 'app/'], $manifest['autoload']['psr-4']);
        $this->assertFalse($manifest['config']['allow-plugins']);
    }

    public function test_unexpected_build_errors_are_preserved_and_an_unknown_unfinished_build_is_untouched(): void
    {
        $root = storage_path('framework/testing/agent-flo-build-error-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/candidate');
        $package = ['name' => AgentFloHost::NAME];
        File::put($root.'/candidate/composer.json', json_encode($package, JSON_THROW_ON_ERROR));
        $record = ['name' => AgentFloHost::NAME, 'version' => '0.2.0', 'commit' => str_repeat('a', 40),
            'path' => $root.'/candidate'];
        $host = new class($root, $record) extends AgentFloHost
        {
            public int $attempts = 0;

            public function __construct(string $root, private readonly array $record)
            {
                parent::__construct($root);
            }

            protected function candidateRecord(): array
            {
                return $this->record;
            }

            protected function resolveDependencies(string $tmp): void
            {
                $this->attempts++;
                throw new \RuntimeException('Controlled unexpected build error.');
            }
        };
        try {
            $caught = null;
            try {
                $host->ensure();
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertNotNull($caught);
            $this->assertSame('Controlled unexpected build error.', $caught->getPrevious()?->getMessage());
            $failed = glob($root.'/hosts/*.failed-*');
            $this->assertCount(1, $failed);
            $this->assertStringContainsString(str_replace('\\', '/', $failed[0].'/build.log'), str_replace('\\', '/', $caught->getMessage()));
            $this->assertSame('Controlled unexpected build error.', File::get($failed[0].'/build.log'));
            $this->assertSame([], glob($root.'/hosts/*.building'));

            $overlay = ConnectorForwardPackages::overlayHash(AgentFloHost::overlay());
            $tmp = $root.'/hosts/build-'.AgentFloHost::inputKey($record, $package, $overlay).'.building';
            File::ensureDirectoryExists($tmp);
            File::put($tmp.'/untouched.txt', 'unknown interrupted work');
            $caught = null;
            try {
                $host->ensure();
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertNotNull($caught);
            $this->assertStringContainsString('unfinished agent-flo host build', $caught->getMessage());
            $this->assertSame(1, $host->attempts);
            $this->assertSame('unknown interrupted work', File::get($tmp.'/untouched.txt'));
            $this->assertSame($failed, glob($root.'/hosts/*.failed-*'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_host_input_identity_includes_the_generated_dependency_manifest(): void
    {
        $this->assertTrue(method_exists(AgentFloHost::class, 'inputKey'), 'The host input key omits its generated manifest.');
        $record = ['name' => 'particle-academy/agent-flo', 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'path' => '/private/selected'];
        $package = ['name' => $record['name'], 'require' => ['php' => '^8.4', 'particle-academy/fancy-flow-php' => '>=0.67 <1']];
        $key = AgentFloHost::inputKey($record, $package, 'driver-v1');
        $package['require']['particle-academy/fancy-flow-php'] = '>=0.68 <1';
        $this->assertNotSame($key, AgentFloHost::inputKey($record, $package, 'driver-v1'));
        $this->assertNotSame($key, AgentFloHost::inputKey($record, $package, 'driver-v2'));
    }

    public function test_a_missing_cached_host_manifest_refuses_without_reading_a_missing_file(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Agent-flo host cache identity or driver bytes changed.');
        $method = new \ReflectionMethod(AgentFloHost::class, 'verify');
        $method->invoke(new AgentFloHost, storage_path('framework/testing/missing-host-'.bin2hex(random_bytes(6))),
            ['commit' => str_repeat('a', 40)], 'overlay', ['key' => str_repeat('a', 64),
                'candidate' => ['commit' => str_repeat('a', 40)], 'overlay' => 'overlay', 'manifest_sha256' => str_repeat('b', 64)]);
    }

    public function test_the_capture_class_and_executable_have_distinct_windows_file_names(): void
    {
        $class = base_path('lanes/agent-flo/host/NativeCapture.php');
        $entry = base_path('lanes/agent-flo/host/run-capture.php');
        $this->assertFileExists($class);
        $this->assertFileExists($entry);
        $this->assertNotSame(strtolower($class), strtolower($entry));
        require_once $class;
        $this->assertTrue(class_exists(NativeCapture::class, false));
        $this->assertSame(realpath($class), (new \ReflectionClass(NativeCapture::class))->getFileName());
    }
}
