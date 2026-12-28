<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\TradingCore\TradingCoreRunner;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

final class TradingCoreRunnerTest extends TestCase
{
    public function test_a_previous_driver_log_is_preserved_before_any_new_process(): void
    {
        $directory = storage_path('framework/testing/trading-previous-log-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($directory);
        File::put($directory.'/trading-core-driver.log', 'previous evidence');
        try {
            $refused = false;
            try {
                (new TradingCoreRunner)->execute(42, ['dir' => $directory.'/missing-consumer'], $directory);
            } catch (RuntimeException $error) {
                $refused = str_contains($error->getMessage(), 'Existing trading');
            }
            $this->assertTrue($refused, 'Existing evidence must refuse before launching a driver');
            $this->assertSame('previous evidence', File::get($directory.'/trading-core-driver.log'));
            $this->assertFileDoesNotExist($directory.'/trading-core-job.json');
        } finally {
            $this->assertStringStartsWith(realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR, realpath($directory));
            File::deleteDirectory($directory);
        }
    }
}
