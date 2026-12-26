<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\Support\LabCertificateRemote;
use Tests\Support\PythonCorrectionFixturePolicy;
use Tests\TestCase;

final class PythonCorrectionScopeTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private LabCertificateRemote $remote;

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_tests', 'lab_benchmark_tests', 'lab_benchmarks'] as $table) {
            DB::table($table)->delete();
        }
        $this->root = storage_path('framework/testing/python-scope-'.bin2hex(random_bytes(5)));
        $this->remote = new LabCertificateRemote($this->root);
        config(['lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]);
        $test = (new LabTests)->draft(new TestSpec(lab: 'sites', title: 'Unrelated React-style control', brief: 'b', structural: 's', semantic: 'm', kind: 'site'), 'test');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']]);
        (new LabTests)->requestApproval($test['id']);
        $test = (new LabTests)->approve($test['id']);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lab_lanes')->insert(['run_id' => $run, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'), 'position' => 1,
            'builder' => 'reference', 'runtime' => 'php', 'reference' => 'kit-v1', 'status' => 'clean', 'structural_outcome' => 'pass', 'semantic_outcome' => 'pass',
            'used' => json_encode([['repo' => 'react-fancy', 'name' => '@particle-academy/react-fancy', 'ecosystem' => 'npm', 'version' => '6.30.0', 'reference' => self::SHA]]), 'created_at' => now(), 'updated_at' => now()]);
        $record = [
            'id' => 'python-missing-999999', 'test_id' => 999999, 'revision' => 1, 'digest' => str_repeat('d', 64), 'lane_id' => 999999, 'run_id' => 999999,
            'package' => ['repo' => 'holy-sheet-py', 'name' => 'fancy-holy-sheet', 'ecosystem' => 'pypi', 'version' => '0.9.1', 'reference' => null],
            'report_sha256' => str_repeat('a', 64), 'used_sha256' => str_repeat('b', 64), 'evidence_sha256' => str_repeat('e', 64), 'original_python_sha256' => str_repeat('f', 64),
            'reason' => 'A reviewed exact legacy observation for the isolated scope fixture.',
            'approval' => ['from' => 'reviewer:fixture', 'address' => 'reviewer@example.test', 'message_id' => 'msg_00000000-0000-4000-8000-000000000001'],
        ];
        $this->app->instance(PythonCoverageCorrections::class, PythonCorrectionFixturePolicy::reader([$record], (object) ['report' => '{}', 'used' => '[]']));
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_unrelated_certification_publishes_while_the_python_correction_target_is_missing(): void
    {
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.30.0', 'commit' => self::SHA])
            ->expectsOutputToContain('Python correction health')->assertSuccessful();
        $this->assertNotNull($this->remote->published('react-fancy', '6.30.0'));
    }

    public function test_the_package_consuming_that_correction_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('lab:certify', ['package' => 'holy-sheet-py', 'version' => '0.14.1', 'commit' => self::SHA]));
        $this->assertStringContainsString('missing', Artisan::output());
        $this->assertNull($this->remote->published('holy-sheet-py', '0.14.1'));
    }

    public function test_global_health_is_visible_in_unrelated_plan_page_and_nonzero_read_only_health_check(): void
    {
        $this->assertSame(0, Artisan::call('lab:certify', ['package' => 'react-fancy', 'version' => '6.30.0', 'commit' => self::SHA, '--plan' => true, '--json' => true]));
        $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($plan['satisfied']);
        $this->assertFalse($plan['python_correction_health']['ok']);
        $this->assertSame('python-missing-999999', $plan['python_correction_health']['events'][0]['id']);
        $this->get('/records/certificates')->assertOk()->assertInertia(fn ($page) => $page->component('Records/Certificates')->where('python_correction_health.ok', false));
        $this->assertSame(1, Artisan::call('lab:certify', ['--coverage-health' => true, '--json' => true]));
        $health = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($health['ok']);
        $this->assertFalse($health['signed']);
        $this->assertFalse($health['published']);
    }

    public function test_child_worker_requires_an_explicit_parent_registry_instead_of_defaulting_empty(): void
    {
        $copy = new \PDO('sqlite:'.$this->root.'/evidence.sqlite');
        $copy = null;
        foreach (['missing' => [], 'object' => ['python_corrections' => (object) []], 'null' => ['python_corrections' => null],
            'bindings-missing' => ['python_corrections' => []],
            'bindings-object' => ['python_corrections' => [], 'python_canonical_bindings' => (object) []],
            'bindings-null' => ['python_corrections' => [], 'python_canonical_bindings' => null],
        ] as $kind => $registry) {
            $file = $this->root.'/'.$kind.'-registry.json';
            File::put($file, json_encode(['root' => $this->root, 'version' => '1.0.0', 'commit' => self::SHA, 'pause' => false,
                'config' => ['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->root.'/evidence.sqlite', 'lab.certify.secret_key' => ''], ...$registry]));
            $child = new NativeProcess([PHP_BINARY, base_path('tests/Support/certify-worker.php'), $file], base_path(), ['APP_ENV' => 'testing'], timeout: 30);
            $child->run();
            $this->assertNotSame(0, $child->getExitCode(), $kind);
            $this->assertStringContainsString('explicit parent correction registry', $child->getOutput().$child->getErrorOutput(), $kind);
        }
    }
}
