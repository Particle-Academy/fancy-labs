<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Screens\ScreensBriefs;
use App\Lab\Screens\ScreensRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ScreensConfigurationScopeTest extends TestCase
{
    use RefreshDatabase;

    public static function invalidSettings(): array
    {
        return [['timeout', 'FLABS_SCREENS_TIMEOUT', 0, 'positive integer'],
            ['root', 'FLABS_SCREENS_ROOT', 'relative/screens', 'absolute local directory']];
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_screens_settings_do_not_disable_an_unrelated_artisan_command(string $key, string $env, int|string $value, string $reason): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'list', '--raw'], base_path(),
            KitProcessEnv::make(':memory:', [$env => (string) $value]), null, 30);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        self::assertStringContainsString('lab:run', $process->getOutput());
    }

    #[DataProvider('invalidSettings')]
    public function test_the_screens_lane_reports_its_own_invalid_setting_before_any_build(string $key, string $env, int|string $value, string $reason): void
    {
        Queue::fake();
        $tests = new LabTests;
        $test = $tests->findBySlug(ScreensBriefs::SLUG);
        $test = $tests->approveAsAgent($test['id'], 'unit-fixture', 'Test-definition fixture only; no official run or paid call.');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => ScreensRunner::REFERENCE]]);
        $run = (new LabRuns)->runLane($lanes[0]['id'], reviewPolicy: 'checks');
        config(['lab.screens.'.$key => $value, 'lab.certify.candidates' => storage_path('framework/testing/no-screens-candidate.json')]);
        $report = (new ScreensRunner)->run($run['lanes'][0]['id'], LabTest::fromRow($test));
        self::assertStringContainsString($reason, $report->structural->reasoning);
        self::assertSame('unknown', $report->structural->outcome->value);
        self::assertSame(0, $report->detail['cost_usd']);
    }
}
