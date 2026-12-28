<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\Records\CliSurfaces;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FmsHostWiringTest extends TestCase
{
    use RefreshDatabase;

    private const REPO = 'laravel-feature-management-system';

    public function test_fms_has_a_real_consumer_host_instead_of_advisor_boot_registration(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fms'], LaravelHostPackages::find(self::REPO));
        $this->assertSame(self::REPO, LaravelHostPackages::forReference('fms-http-v1'));
        $this->assertSame(self::REPO, LaravelHostPackages::forSlug('fms-laravel-http-v1'));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fms', 'repo' => self::REPO], (new CandidateInstaller)->resolve(self::REPO));
        $this->assertSame(rtrim((string) config('lab.laravel_host.root'), '/\\').'/candidates', (new SidecarCandidates)->root(self::REPO));
    }

    public function test_the_fms_reference_is_explicitly_zero_paid(): void
    {
        $this->assertContains('fms-http-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_the_new_definition_waits_for_its_own_approval(): void
    {
        $row = (new LabTests)->findBySlug('fms-laravel-http-v1');
        $this->assertNotNull($row);
        $this->assertSame('awaiting_approval', $row['status']);
        $this->assertSame('laravel-host', $row['kind']);
        $this->assertSame([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'fms-http-v1']],
            array_map(static fn (array $lane): array => array_intersect_key($lane, array_flip(['runtime', 'builder', 'model', 'reference'])), (new TestLanes)->forTest($row['id'])));
    }

    public function test_every_original_fms_receipt_is_visible_on_the_run_page(): void
    {
        foreach (['fms-job.json', 'fms-result.json', 'fms-driver-exit.json', 'fms-execution.jsonl', 'fms-server.log',
            'fms-client.log', 'fms-migrate.log', 'fms-live-job.json', 'fms-live.json'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $file), $file);
        }
    }

    public function test_the_coverage_capability_matches_the_single_package_the_runner_can_credit(): void
    {
        $test = (new LabTests)->findBySlug('fms-laravel-http-v1');
        $lanes = (new TestLanes)->forTest($test['id']);
        $applicability = new CoverageApplicability;
        $this->assertTrue($applicability->assess(self::REPO, $test, $lanes)['can_load']);
        $this->assertFalse($applicability->assess('prism-harness', $test, $lanes)['can_load']);
    }

    public static function invalidShapes(): array
    {
        return ['model builder' => [['builder' => 'model'], []], 'node runtime' => [['runtime' => 'node'], []],
            'paid model' => [['model' => 'claude-sonnet-5-5'], []], 'other kind' => [[], ['kind' => 'cowork']],
            'other brief' => [[], ['slug' => 'other']]];
    }

    #[DataProvider('invalidShapes')]
    public function test_only_the_new_named_reference_can_use_the_fms_runner(array $laneChanges, array $testChanges): void
    {
        $test = array_replace(['lab' => 'sites', 'kind' => 'laravel-host', 'slug' => 'fms-laravel-http-v1'], $testChanges);
        $lane = array_replace(['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'fms-http-v1'], $laneChanges);
        $this->assertStringContainsString('FMS', implode(' ', LaneCatalog::errors($lane, $test)));
    }

    public function test_a_boot_only_class_list_cannot_be_persisted_as_fms_execution(): void
    {
        Queue::fake();
        $root = storage_path('framework/testing/fms-boot-only-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root.'/vendor/composer');
        try {
            $packages = [['name' => 'particle-academy/laravel-fms', 'version' => '0.12.0',
                'source' => ['url' => 'https://github.com/Particle-Academy/'.self::REPO, 'reference' => str_repeat('a', 40)]]];
            File::put($root.'/composer.lock', json_encode(['packages' => $packages]));
            File::put($root.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
            $tests = new LabTests;
            $row = $tests->findBySlug('audit-log-host-v1');
            $tests->approveAsAgent($row['id'], 'test', 'private persistence control');
            $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'audit-log-v1']], reviewPolicy: 'checks');
            $used = new \ReflectionMethod(RunLaneJob::class, 'used');
            $summary = ['package' => self::REPO, 'project_dir' => $root, 'loaded' => ['particle-academy/laravel-fms']];
            $result = $used->invoke(new RunLaneJob($run['lanes'][0]['id']), ['instrument' => 'laravel-host'], $summary);
            $this->assertArrayNotHasKey(self::REPO, array_column($result, 'reference', 'repo'), 'Import and registration are not feature decisions.');
            $this->assertStringContainsString('fms', strtolower($result['error'] ?? ''));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
