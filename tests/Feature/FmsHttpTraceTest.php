<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\FmsTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Recorder unit checks use a synthetic parent; they confer no candidate execution evidence. */
final class FmsHttpTraceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('lanes/laravel-host/laravel-fms/host/app/Lab/FmsTrace.php');
        $this->root = storage_path('framework/testing/fms-trace-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab-fms.trace' => $this->root.'/trace.jsonl', 'lab-fms.nonce' => str_repeat('d', 64), 'lab-fms.trace_bytes' => 4096, 'lab-fms.trace_records' => 2]);
        $request = Request::create('/__fms/one/quota');
        $request->headers->set('X-Lab-Fms-Action', 'quota-one-0');
        $request->attributes->set('fms_subject', 'one');
        $this->app->instance('request', $request);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_provider_startup_records_nothing_and_http_records_only_bounded_parent_returns(): void
    {
        $this->record();
        $this->assertFileDoesNotExist($this->root.'/trace.jsonl');
        request()->attributes->set('fms_observe', true);
        $this->record();
        $this->record();
        $events = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->root.'/trace.jsonl', FILE_IGNORE_NEW_LINES));
        $this->assertSame([1, 2], array_column($events, 'index'));
        $this->assertSame(['quota-one-0', 'quota-one-0'], array_column($events, 'action'));
        $this->assertSame([true, true], array_column($events, 'value'));
        $this->assertSame(hash_file('sha256', __FILE__), $events[0]['sha256']);
        $this->assertSame(hash('sha256', str_repeat('d', 64)), $events[0]['nonce_sha256']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bounds');
        $this->record();
    }

    public static function invalidBounds(): array
    {
        return ['no bytes' => ['trace_bytes', 0], 'no records' => ['trace_records', 0], 'too few bytes' => ['trace_bytes', 1]];
    }

    #[DataProvider('invalidBounds')]
    public function test_invalid_or_exhausted_bounds_never_record_a_partial_return(string $key, int $value): void
    {
        request()->attributes->set('fms_observe', true);
        config(['lab-fms.'.$key => $value]);
        $caught = null;
        try {
            $this->record();
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught, 'An invalid FMS trace bound was accepted.');
        $this->assertStringContainsString('bound', $caught->getMessage());
        $this->assertSame('', is_file($this->root.'/trace.jsonl') ? File::get($this->root.'/trace.jsonl') : '');
    }

    private function record(): void
    {
        FmsTrace::returned(FmsSyntheticParent::class, 'run', 'exports', FmsSyntheticParent::run());
    }
}

final class FmsSyntheticParent
{
    public static function run(): bool
    {
        return true;
    }
}
