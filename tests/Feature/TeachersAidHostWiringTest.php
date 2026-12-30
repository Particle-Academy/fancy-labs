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
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TeachersAidHostWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_teachers_aid_can_be_selected_for_its_real_consumer_host(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/teachers-aid'], LaravelHostPackages::find('teachers-aid'));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/teachers-aid', 'repo' => 'teachers-aid'],
            (new CandidateInstaller)->resolve('teachers-aid'));
        $this->assertSame(rtrim((string) config('lab.laravel_host.root'), '/\\').'/candidates', (new SidecarCandidates)->root('teachers-aid'));
        $this->assertSame('teachers-aid', LaravelHostPackages::forReference('teachers-aid-v1'));
        $this->assertSame('teachers-aid', LaravelHostPackages::forSlug('teachers-aid-host-v1'));
    }

    public function test_the_named_reference_is_zero_paid_and_needs_its_own_approval(): void
    {
        $this->assertContains('teachers-aid-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $test = (new LabTests)->findBySlug('teachers-aid-host-v1');
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $this->assertSame('laravel-host', $test['kind']);
        $this->assertSame([['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'teachers-aid-v1']],
            array_map(static fn (array $lane): array => array_intersect_key($lane, array_flip(['runtime', 'builder', 'model', 'reference'])), (new TestLanes)->forTest($test['id'])));
    }

    public function test_only_teachers_aid_is_required_by_the_new_reference(): void
    {
        $test = (new LabTests)->findBySlug('teachers-aid-host-v1');
        $this->assertNotNull($test);
        $lanes = (new TestLanes)->forTest($test['id']);
        $map = new CoverageApplicability;
        $this->assertTrue($map->assess('teachers-aid', $test, $lanes)['can_load']);
        $this->assertFalse($map->assess('prism', $test, $lanes)['can_load']);
        $this->assertFalse($map->assess('laravel-courses', $test, $lanes)['can_load']);
    }

    public function test_importing_the_package_cannot_be_persisted_as_teachers_aid_execution(): void
    {
        Queue::fake();
        $root = storage_path('framework/testing/teachers-boot-only-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root.'/vendor/composer');
        try {
            $packages = [['name' => 'particle-academy/teachers-aid', 'version' => '0.3.0',
                'source' => ['url' => 'https://github.com/Particle-Academy/teachers-aid', 'reference' => str_repeat('a', 40)]]];
            File::put($root.'/composer.lock', json_encode(['packages' => $packages]));
            File::put($root.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
            $tests = new LabTests;
            $row = $tests->findBySlug('audit-log-host-v1');
            $tests->approveAsAgent($row['id'], 'test', 'private persistence control');
            $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'audit-log-v1']], reviewPolicy: 'checks');
            $method = new \ReflectionMethod(RunLaneJob::class, 'used');
            $summary = ['package' => 'teachers-aid', 'project_dir' => $root, 'loaded' => ['particle-academy/teachers-aid']];
            $result = $method->invoke(new RunLaneJob($run['lanes'][0]['id']), ['instrument' => 'laravel-host'], $summary);
            $this->assertArrayNotHasKey('teachers-aid', array_column($result, 'reference', 'repo'), 'An import is not a proposed turn or reviewed database write.');
            $this->assertStringContainsString('original Teachers-aid lane receipts', $result['error'] ?? '');
        } finally {
            File::deleteDirectory($root);
        }
    }
}
