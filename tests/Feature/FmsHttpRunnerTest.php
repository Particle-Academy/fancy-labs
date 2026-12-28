<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FmsHttpCapture;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class FmsHttpRunnerTest extends TestCase
{
    public function test_a_foreign_directory_refuses_without_creating_a_run_directory(): void
    {
        $root = storage_path('framework/testing/fms-foreign-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root);
        config(['lab.kit_site.root' => $root]);
        try {
            $caught = null;
            try {
                (new FmsHttpCapture)->execute(42, $root.'/absent-host', $root.'/foreign');
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(RuntimeException::class, $caught);
            $this->assertStringContainsString('own lane directory', $caught->getMessage());
            $this->assertDirectoryDoesNotExist($root.'/runs');
            $this->assertDirectoryDoesNotExist($root.'/foreign');
        } finally {
            File::deleteDirectory($root);
        }
    }

    public static function receipts(): array
    {
        return array_map(static fn (string $file): array => [$file], ['fms-job.json', 'fms-result.json', 'fms-driver-exit.json',
            'fms-execution.jsonl', 'fms-server.log', 'fms-client.log', 'fms-migrate.log', 'fms-live-job.json', 'fms-live.json', 'host.sqlite']);
    }

    #[DataProvider('receipts')]
    public function test_previous_receipts_refuse_before_a_host_or_process_is_touched(string $file): void
    {
        $root = storage_path('framework/testing/fms-prior-'.bin2hex(random_bytes(5)));
        $dir = $root.'/runs/lane-42';
        File::ensureDirectoryExists($dir);
        File::put($dir.'/'.$file, 'previous evidence');
        config(['lab.kit_site.root' => $root]);
        try {
            $caught = null;
            try {
                (new FmsHttpCapture)->execute(42, $root.'/absent-host', $dir);
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(RuntimeException::class, $caught, 'The FMS capture overwrote previous evidence.');
            $this->assertStringContainsString('Existing FMS', $caught->getMessage());
            $this->assertSame('previous evidence', File::get($dir.'/'.$file));
            if ($file !== 'fms-job.json') {
                $this->assertFileDoesNotExist($dir.'/fms-job.json');
            }
        } finally {
            File::deleteDirectory($root);
        }
    }
}
