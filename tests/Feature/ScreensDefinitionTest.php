<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CoverageApplicability;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Screens\ScreensBriefs;
use App\Lab\Screens\ScreensRunner;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScreensDefinitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_configuration_declares_every_finite_screens_limit(): void
    {
        $this->assertSame(storage_path('app/screens'), config('lab.screens.root'));
        foreach (['timeout' => 120, 'action_timeout_ms' => 10000, 'ssr_timeout_ms' => 10000,
            'diagnostic_limit' => 20, 'diagnostic_chars' => 1000, 'settle_frames' => 30, 'stable_frames' => 3, 'quiet_window_ms' => 750] as $key => $default) {
            $this->assertSame($default, config('lab.screens.'.$key), $key);
        }
    }

    public function test_the_owner_can_override_screens_limits_through_the_lab_configuration(): void
    {
        $repository = Env::getRepository();
        $before = $repository->get('FLABS_SCREENS_TIMEOUT');
        $repository->set('FLABS_SCREENS_TIMEOUT', '77');
        try {
            $declared = require config_path('lab.php');
            $this->assertSame(77, $declared['screens']['timeout'] ?? null);
        } finally {
            if ($before === null) {
                $repository->clear('FLABS_SCREENS_TIMEOUT');
            } else {
                $repository->set('FLABS_SCREENS_TIMEOUT', $before);
            }
        }
    }

    public function test_the_migration_only_requests_approval_and_is_idempotent(): void
    {
        $this->assertTrue(class_exists(ScreensBriefs::class), 'The screens definition is missing.');
        $path = database_path('migrations/2026_12_22_000400_add_screens_consumer_test.php');
        $this->assertFileExists($path);
        $migration = require $path;
        $migration->up();
        $migration->up();
        $test = (new LabTests)->findBySlug(ScreensBriefs::SLUG);
        $this->assertSame('awaiting_approval', $test['status']);
        $this->assertSame('screens', $test['kind']);
        $this->assertSame(1, DB::table('lab_tests')->where('slug', ScreensBriefs::SLUG)->count());
        $this->assertSame(0, DB::table('lab_runs')->count());
        $this->assertSame(['screens-v1'], DB::table('lab_test_lanes')->where('test_id', $test['id'])->pluck('reference')->all());
        $this->assertContains('screens-v1', LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertSame(ScreensRunner::REFERENCE, 'screens-v1');
    }

    public function test_only_the_runners_measurable_package_allowlist_is_loadable(): void
    {
        $test = ['lab' => 'sites', 'kind' => 'screens', 'slug' => 'screens-consumer-v1'];
        $lanes = [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'screens-v1']];
        $map = new CoverageApplicability;
        $this->assertTrue($map->assess('fancy-screens', $test, $lanes)['can_load']);
        $this->assertTrue($map->assess('fancy-doc-commons', $test, $lanes)['can_load']);
        $this->assertFalse($map->assess('react-fancy', $test, $lanes)['can_load']);
        $this->assertFalse($map->assess('fancy-screens', $test, [['runtime' => 'php', 'builder' => 'model', 'reference' => null]])['can_load']);
    }

    public function test_missing_selection_is_refused_before_any_official_run_or_lane_exists(): void
    {
        Queue::fake();
        $root = storage_path('framework/testing/screens-preflight-'.bin2hex(random_bytes(6)));
        config(['lab.screens.root' => $root, 'lab.certify.candidates' => $root.'/absent-registry.json']);
        $tests = new LabTests;
        $draft = $tests->findBySlug(ScreensBriefs::SLUG);
        $test = $tests->approveAsAgent($draft['id'], 'agent:unit-control', 'Private fixture approval only.');
        try {
            $exit = Artisan::call('lab:run', ['tests' => [ScreensBriefs::SLUG], '--review-policy' => 'checks', '--no-learnings' => true]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('lab:install-candidate fancy-screens', Artisan::output());
            $this->assertSame(0, DB::table('lab_runs')->count());
            $this->assertSame(0, DB::table('lab_lanes')->count());
            $this->assertDirectoryDoesNotExist($root);
            Queue::assertNothingPushed();
        } finally {
            File::deleteDirectory($root);
        }
    }
}
