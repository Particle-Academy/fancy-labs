<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitManifest;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\TradingCore\TradingCoreRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TradingCoreWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_trading_root_has_a_retained_candidate_route(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-trading', 'repo' => 'fancy-trading-js'],
            (new CandidateInstaller)->resolve('fancy-trading-js'));
    }

    public function test_the_whole_kit_site_can_measure_an_unreleased_trading_engine(): void
    {
        // fancy-trading-ui runs on it there, so its certificate needs the whole
        // kit test, and a candidate has to be a package the site host installs.
        $this->assertContains('@particle-academy/fancy-trading', KitManifest::read()['npm']);
    }

    public function test_the_core_consumer_reference_is_explicitly_zero_paid(): void
    {
        $this->assertContains('trading-core-reference-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_only_its_own_reference_wrapper_without_a_model_is_eligible(): void
    {
        $test = ['lab' => TestSpec::LAB_SITES, 'kind' => TradingCoreRunner::KIND];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => TradingCoreRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        foreach ([['model' => 'sonnet'], ['runtime' => 'node'], ['reference' => 'kit-v1'], ['builder' => 'model']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $test));
        }
        $this->assertNotEmpty(LaneCatalog::errors($lane, array_replace($test, ['kind' => 'site'])));
    }

    public function test_the_certificate_gate_finds_its_reference_lane_and_no_other(): void
    {
        $test = ['id' => 155, 'lab' => TestSpec::LAB_SITES, 'kind' => TradingCoreRunner::KIND, 'slug' => TradingCoreRunner::REFERENCE];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => TradingCoreRunner::REFERENCE];
        $reader = new CoverageApplicability;
        $this->assertTrue($reader->assess('fancy-trading-js', $test, [$lane])['can_load']);
        foreach ([['model' => 'sonnet'], ['runtime' => 'node'], ['reference' => 'trading-core-v1'], ['builder' => 'model']] as $change) {
            $this->assertFalse($reader->assess('fancy-trading-js', $test, [array_replace($lane, $change)])['can_load']);
        }
        $this->assertFalse($reader->assess('fancy-trading-js', array_replace($test, ['slug' => 'other']), [$lane])['can_load']);
        $this->assertFalse($reader->assess('react-fancy', $test, [$lane])['can_load']);
    }

    public function test_package_metadata_without_original_execution_cannot_persist_credit(): void
    {
        Queue::fake();
        $root = storage_path('framework/testing/trading-import-only-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root.'/node_modules/@particle-academy/fancy-trading');
        try {
            $record = ['name' => '@particle-academy/fancy-trading', 'version' => '0.2.1',
                'resolved' => 'git+https://github.com/Particle-Academy/fancy-trading-js.git#'.str_repeat('a', 40)];
            $lock = ['lockfileVersion' => 3, 'packages' => ['node_modules/@particle-academy/fancy-trading' => $record]];
            File::put($root.'/package-lock.json', json_encode($lock));
            File::put($root.'/node_modules/.package-lock.json', json_encode($lock));
            File::put($root.'/node_modules/@particle-academy/fancy-trading/package.json', json_encode([
                'name' => $record['name'], 'version' => $record['version'],
                'repository' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/fancy-trading-js'],
            ]));
            $tests = new LabTests;
            $row = $tests->findBySlug('audit-log-host-v1');
            $tests->approveAsAgent($row['id'], 'test', 'private metadata-only control');
            $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'audit-log-v1']], reviewPolicy: 'checks');
            $used = new \ReflectionMethod(RunLaneJob::class, 'used');
            $this->assertArrayHasKey('fancy-trading-js', array_column(UsedPackages::fromProject($root, [$record['name']]), 'reference', 'repo'));
            $summary = ['project_dir' => $root, 'loaded' => [$record['name']]];
            $result = $used->invoke(new RunLaneJob($run['lanes'][0]['id']), ['instrument' => 'trading-core'], $summary);
            $this->assertArrayNotHasKey('fancy-trading-js', array_column($result, 'reference', 'repo'));
            $this->assertStringContainsString('trading', strtolower($result['error'] ?? ''));
        } finally {
            $this->assertStringStartsWith(realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR, realpath($root));
            File::deleteDirectory($root);
        }
    }
}
