<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitServerLog;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use ReflectionProperty;
use Tests\TestCase;
use Throwable;

final class KitServerPumpFailureTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-pump-failure-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/directory');
        config(['lab.kit_site.root' => $this->root]);
    }

    protected function tearDown(): void
    {
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public function test_a_pump_records_the_first_exception_and_still_publishes_the_other_stream(): void
    {
        $server = $this->broken();
        $failure = $this->failure($server);
        self::assertFileExists($this->root.'/server-pump-error.json');
        $bytes = File::get($this->root.'/server-pump-error.json');
        $artifact = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('pump', $artifact['phase']);
        self::assertSame($failure::class, $artifact['class']);
        self::assertSame($failure->getMessage(), $artifact['message']);
        self::assertFileExists($this->root.'/other.log');
        self::assertStringContainsString('other stream', File::get($this->root.'/other.log'));
        $this->failure($server);
        self::assertSame($bytes, File::get($this->root.'/server-pump-error.json'), 'The first failure must survive later pumps.');
    }

    public function test_error_recording_preserves_an_existing_artifact_and_the_original_exception(): void
    {
        File::put($this->root.'/server-pump-error.json', 'preserved existing artifact');
        $failure = $this->failure($this->broken());
        self::assertStringContainsString('linked file or directory', $failure->getMessage());
        self::assertSame('preserved existing artifact', File::get($this->root.'/server-pump-error.json'));
    }

    public function test_the_log_attempt_limit_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new KitServerLog($this->root.'/invalid.log', 4096, 0);
    }

    public function test_the_recorded_exception_text_respects_the_configured_byte_bound(): void
    {
        config(['lab.kit_site.server_log_max_bytes' => 64]);
        $failure = $this->failure($this->broken());
        self::assertGreaterThan(64, strlen($failure->getMessage()));
        self::assertFileExists($this->root.'/server-pump-error.json');
        $artifact = json_decode(File::get($this->root.'/server-pump-error.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertLessThanOrEqual(64, strlen($artifact['message']));
        self::assertTrue($artifact['message_truncated']);
    }

    private function broken(): KitSiteServer
    {
        $server = new KitSiteServer($this->root, $this->root);
        (new ReflectionProperty($server, 'phpLog'))->setValue($server, new KitServerLog($this->root.'/directory', 4096));
        $other = new KitServerLog($this->root.'/other.log', 4096);
        $other->append('out', 'other stream');
        (new ReflectionProperty($server, 'ssrLog'))->setValue($server, $other);

        return $server;
    }

    private function failure(KitSiteServer $server): Throwable
    {
        try {
            $server->pump();
        } catch (Throwable $error) {
            return $error;
        }
        self::fail('The actual pump failure must be propagated.');
    }
}
