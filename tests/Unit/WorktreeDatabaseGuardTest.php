<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorktreeDatabaseGuardTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        $this->fixture = dirname(__DIR__, 2).'/storage/framework/testing/db-guard-'.bin2hex(random_bytes(8));
        foreach (['repos/fancy-labs', 'sandbox/worktree'] as $checkout) {
            $base = $this->fixture.'/'.$checkout;
            foreach (['bootstrap/cache', 'config', 'storage/framework', 'routes'] as $dir) {
                mkdir($base.'/'.$dir, 0777, true);
            }
            $source = getenv('WORKTREE_GUARD_TEST_BASELINE') ?: dirname(__DIR__, 2);
            copy($source.'/bootstrap/app.php', $base.'/bootstrap/app.php');
            copy($source.'/config/database.php', $base.'/config/database.php');
            file_put_contents($base.'/bootstrap/providers.php', '<?php return [];');
            file_put_contents($base.'/config/app.php', '<?php return ["env" => env("APP_ENV", "production")];');
            touch($base.'/storage/local.sqlite');
        }
        file_put_contents($this->fixture.'/project.json', json_encode(['repos' => [['name' => 'fancy-labs', 'path' => 'repos/fancy-labs']]]));
    }

    protected function tearDown(): void
    {
        // The random fixture is owned by this test; unlink junctions before recursive cleanup.
        (new Filesystem)->deleteDirectory($this->fixture);
    }

    public static function rejectedCases(): array
    {
        return array_combine($cases = [
            'inherited-flabs', 'inherited-workspace', 'testing-env', 'url', 'sqlserver-dsn', 'cached',
            'absolute-artisan', 'named', 'read-name', 'write-name', 'direct-name', 'extension',
            'dynamic', 'dynamic-url', 'connect-using', 'factory', 'late-config', 'reconnect', 'cached-return', 'migration-option',
            'read', 'read-list', 'write', 'direct', 'pooled',
            'shared-sqlite', 'relative-sqlite', 'sqlite-uri', 'sqlite-options', 'sqlite-pragmas',
            'storage-junction', 'storage-root-junction', 'file-junction', 'late-junction', 'missing-registry',
        ], array_map(fn ($case) => [$case], $cases));
    }

    #[DataProvider('rejectedCases')]
    public function test_rejects_before_any_provider_or_connector_can_use_the_database(string $case): void
    {
        $result = $this->probe($case);
        $this->assertSame(23, $result['exit'], json_encode($result));
        $this->assertSame('App\\Support\\Database\\WorktreeDatabaseViolation', $result['error']);
        $this->assertSame(0, $result['connectors']);
        $this->assertSame(0, $result['extensions']);
        $this->assertStringNotContainsString('secret-fixture', $result['message']);
        if ($case === 'cached') {
            $this->assertTrue($result['cached']);
        }
        if (in_array($case, ['inherited-flabs', 'inherited-workspace', 'testing-env', 'url', 'sqlserver-dsn', 'cached', 'absolute-artisan', 'shared-sqlite', 'relative-sqlite', 'sqlite-uri', 'storage-junction', 'missing-registry'], true)) {
            $this->assertFalse($result['providers'], 'Guard ran too late');
        }
    }

    public static function allowedCases(): array
    {
        return [['memory'], ['owned-sqlite'], ['default-sqlite'], ['primary'], ['case-normalized-primary'], ['safe-read-write']];
    }

    #[DataProvider('allowedCases')]
    public function test_permits_isolated_sqlite_and_the_registered_primary(string $case): void
    {
        $result = $this->probe($case);
        $this->assertSame(0, $result['exit'], json_encode($result));
        $this->assertSame(1, $result['connectors']);
        if ($case === 'default-sqlite') {
            $this->assertSame(strtolower(str_replace('\\', '/', $this->fixture)).'/sandbox/worktree/storage/worktree.sqlite', strtolower(str_replace('\\', '/', $result['database'])));
        }
    }

    public function test_launcher_clears_all_three_environment_channels_before_loading_artisan(): void
    {
        $base = $this->fixture.'/sandbox/worktree';
        mkdir($base.'/scripts');
        mkdir($base.'/vendor');
        $source = dirname(__DIR__, 2).'/scripts/worktree-artisan.php';
        $this->assertFileExists($source);
        copy($source, $base.'/scripts/worktree-artisan.php');
        file_put_contents($base.'/vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';');
        file_put_contents($base.'/artisan', <<<'PHP'
        <?php
        $out = [];
        foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_URL', 'FLABS_DB_DATABASE', 'DB_PASSWORD', 'DB_UNFAMILIAR'] as $key) {
            $out[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        }
        echo json_encode($out);
        PHP);
        // Auto-prepend simulates the competing $_SERVER/$_ENV precedence too.
        file_put_contents($base.'/poison.php', '<?php $_ENV["DB_PASSWORD"] = $_SERVER["DB_PASSWORD"] = "secret-fixture";');
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file='.$base.'/poison.php', $base.'/scripts/worktree-artisan.php', '--version'], $this->fixture.'/repos/fancy-labs', ['DB_CONNECTION' => 'pgsql', 'DB_URL' => 'postgres://secret-fixture@never.invalid/flabs', 'DB_DATABASE' => 'flabs', 'DB_PASSWORD' => 'secret-fixture', 'DB_UNFAMILIAR' => 'secret-fixture', 'FLABS_DB_DATABASE' => 'flabs']);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $out = json_decode($process->getOutput(), true);
        $this->assertSame(['sqlite', 'sqlite', 'sqlite'], $out['DB_CONNECTION']);
        foreach (['DB_URL', 'FLABS_DB_DATABASE'] as $key) {
            $this->assertContains($out[$key][0], [false, '']); // Windows removes empty process vars.
            $this->assertSame(['', ''], array_slice($out[$key], 1));
        }
        $this->assertSame([false, null, null], $out['DB_PASSWORD']);
        $this->assertSame([false, null, null], $out['DB_UNFAMILIAR']);
        $this->assertCount(1, array_unique($out['DB_DATABASE']));
        $this->assertFileExists($out['DB_DATABASE'][0]);
        $this->assertStringStartsWith(strtolower(str_replace('\\', '/', $base)).'/storage/', strtolower(str_replace('\\', '/', $out['DB_DATABASE'][0])));
    }

    private function probe(string $case): array
    {
        $process = new Process([PHP_BINARY, __DIR__.'/../Support/worktree-db-probe.php', dirname(__DIR__, 2), $this->fixture, $case], $this->fixture.'/repos/fancy-labs');
        $process->setTimeout(30);
        $process->run();
        $result = json_decode($process->getOutput(), true);
        $this->assertIsArray($result, $process->getErrorOutput().$process->getOutput());

        return ['exit' => $process->getExitCode()] + $result;
    }
}
