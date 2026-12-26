<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Pwa\PwaChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PwaLifecycleTest extends TestCase
{
    public function test_the_selected_package_has_a_zero_paid_candidate_route(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-pwa', 'repo' => 'fancy-pwa'],
            (new CandidateInstaller)->resolve('fancy-pwa'));
        $this->assertContains('pwa-lifecycle-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_complete_lifecycle_observations_pass(): void
    {
        $result = PwaChecks::evaluate(self::good(), 0);
        $this->assertSame([], $result['failures']);
        $this->assertSame(PwaChecks::STEPS, array_column($result['steps'], 'call'));
        $this->assertNotContains(false, array_column($result['steps'], 'pass'));
    }

    public static function defects(): array
    {
        return [
            'first claim reloaded' => ['first-control', ['first', 'navigations'], 1],
            'first claim lost typed input' => ['first-control', ['first', 'input_after'], ''],
            'worker never took control' => ['first-control', ['first', 'controlled'], false],
            'no waiting update' => ['update-waits', ['waiting', 'worker_waiting'], false],
            'waiting update reloaded' => ['update-waits', ['waiting', 'navigations'], 1],
            'update was not reported' => ['update-waits', ['waiting', 'update_available'], false],
            'acceptance did not reload' => ['accept-update', ['accepted', 'navigations'], 0],
            'acceptance reloaded twice' => ['accept-update', ['accepted', 'navigations'], 2],
            'accepted stale build' => ['accept-update', ['accepted', 'build'], 'build-a'],
            'other tab stayed stale' => ['multiple-tabs', ['tabs', 'after'], ['build-b', 'build-a']],
            'other tab reloaded twice' => ['multiple-tabs', ['tabs', 'navigations'], [1, 2]],
            'one tab reloaded before acceptance' => ['multiple-tabs', ['tabs', 'before_navigations'], [0, 1]],
            'offline app did not open' => ['offline', ['offline', 'opened'], false],
            'offline app opened stale build' => ['offline', ['offline', 'build'], 'build-a'],
            'plugin worker did not change' => ['production-plugin', ['plugin', 'distinct_workers'], false],
            'manifest absent' => ['production-plugin', ['plugin', 'manifest'], false],
            'console crash' => ['browser-health', ['console_errors'], ['application crashed']],
            'external request' => ['browser-health', ['external_requests'], ['https://example.com/unexpected']],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_observation_defect_fails(string $step, array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertContains($step, array_column(PwaChecks::evaluate($capture, 0)['failures'], 'check'));
    }

    public function test_nonzero_exit_and_missing_observations_cannot_pass(): void
    {
        $this->assertNotEmpty(PwaChecks::evaluate(self::good(), 17)['failures']);
        $this->assertNotEmpty(PwaChecks::evaluate([], 0)['failures']);
    }

    public static function good(): array
    {
        return ['schema' => 'flabs.pwa-lifecycle.v1',
            'first' => ['navigations' => 0, 'input_after' => 'PWA unsaved draft', 'controlled' => true, 'build' => 'build-a'],
            'waiting' => ['worker_waiting' => true, 'update_available' => true, 'navigations' => 0, 'build' => 'build-a'],
            'accepted' => ['navigations' => 1, 'build' => 'build-b', 'controlled' => true],
            'tabs' => ['before' => ['build-a', 'build-a'], 'after' => ['build-b', 'build-b'], 'before_navigations' => [0, 0], 'navigations' => [1, 1], 'waiting' => [true, true]],
            'offline' => ['opened' => true, 'build' => 'build-b', 'controlled' => true],
            'plugin' => ['manifest' => true, 'worker' => true, 'distinct_workers' => true],
            'console_errors' => [], 'external_requests' => [], 'errors' => []];
    }
}
