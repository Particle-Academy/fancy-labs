<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InertiaServerLabTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reference_is_a_zero_paid_site_lane(): void
    {
        self::assertContains('inertia-server', TestSpec::SITE_KINDS);
        self::assertArrayHasKey('inertia-server-v1', LaneCatalog::REFERENCES['sites']);
        self::assertContains('inertia-server-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_the_package_uses_the_existing_isolated_python_candidate_path(): void
    {
        self::assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-inertia-server'], InertiaServerPackages::find('fancy-inertia-server'));
        self::assertNull(InertiaServerPackages::find('other-package'));
    }

    public function test_the_definition_only_requests_approval_and_has_one_reference_lane(): void
    {
        $test = DB::table('lab_tests')->where('slug', 'fancy-inertia-server-v1')->first();
        self::assertNotNull($test);
        self::assertSame('awaiting_approval', $test->status);
        self::assertSame('inertia-server', $test->kind);
        self::assertSame(1, DB::table('lab_tests')->where('slug', 'fancy-inertia-server-v1')->count());
        $lanes = DB::table('lab_test_lanes')->where('test_id', $test->id)->get();
        self::assertCount(1, $lanes);
        self::assertSame('reference', $lanes[0]->builder);
        self::assertSame('inertia-server-v1', $lanes[0]->reference);
    }

    public function test_rerunning_the_migration_preserves_the_definition_and_its_approval_state(): void
    {
        $before = DB::table('lab_tests')->where('slug', 'fancy-inertia-server-v1')->first();
        $lanes = DB::table('lab_test_lanes')->where('test_id', $before->id)->get()->toArray();
        $migration = require database_path('migrations/2026_12_22_000100_add_inertia_server_test.php');
        try {
            $migration->up();
        } catch (\Throwable $error) {
            self::fail('An already-applied definition must be a no-op: '.$error->getMessage());
        }
        self::assertSame(1, DB::table('lab_tests')->where('slug', 'fancy-inertia-server-v1')->count());
        self::assertEquals($before, DB::table('lab_tests')->where('id', $before->id)->first());
        self::assertEquals($lanes, DB::table('lab_test_lanes')->where('test_id', $before->id)->get()->toArray());
    }

    public function test_only_the_configured_protocol_lane_can_load_this_package(): void
    {
        $test = ['lab' => 'sites', 'kind' => 'inertia-server', 'slug' => 'fancy-inertia-server-v1'];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'inertia-server-v1'];
        $index = new CoverageApplicability;
        self::assertTrue($index->assess('fancy-inertia-server', $test, [$lane])['can_load']);
        self::assertFalse($index->assess('react-fancy', $test, [$lane])['can_load']);
        self::assertFalse($index->assess('fancy-inertia-server', $test, [array_replace($lane, ['reference' => 'kit-v1'])])['can_load']);
    }

    public function test_preflight_names_the_missing_retained_candidate(): void
    {
        config(['lab.certify.candidates' => storage_path('framework/testing/missing-'.bin2hex(random_bytes(8)).'.json')]);
        $test = (array) DB::table('lab_tests')->where('slug', 'fancy-inertia-server-v1')->first();
        $assessment = (new BenchmarkCandidates)->assess($test);
        self::assertTrue($assessment['determined']);
        self::assertSame(['fancy-inertia-server'], array_column($assessment['required'], 'repo'));
        self::assertSame(['fancy-inertia-server'], $assessment['missing']);
    }
}
