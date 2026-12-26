<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\HashChain\HashChainBrief;
use App\Lab\HashChain\HashChainChecks;
use App\Lab\HashChain\HashChainHost;
use App\Lab\HashChain\HashChainPackages;
use App\Lab\HashChain\HashChainRunner;
use App\Lab\HashChain\HashChainUsage;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\RunLog;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\HashChainEvidence;
use Tests\TestCase;

final class HashChainLaneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_candidate_has_a_zero_paid_test_awaiting_independent_approval(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug(HashChainBrief::SLUG);
        $this->assertNotNull($test);
        $this->assertSame(['sites', 'hash-chain', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $this->assertSame(HashChainBrief::get()['structural'], $test['structural']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertSame([['php', 'reference', null, HashChainRunner::REFERENCE]], array_map(static fn ($lane) => [$lane['runtime'], $lane['builder'], $lane['model'], $lane['reference']], $lanes));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => HashChainPackages::NAME, 'repo' => HashChainPackages::REPO], (new CandidateInstaller)->resolve(HashChainPackages::REPO));
        $this->assertSame([HashChainPackages::REPO], BenchmarkCandidates::declared(HashChainRunner::KIND));
        $this->assertTrue((new CoverageApplicability)->assess(HashChainPackages::REPO, $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-sign-php', $test, $lanes)['can_load']);
        $before = DB::table('lab_tests')->orderBy('id')->get()->toJson();
        (require database_path('migrations/2026_12_25_000100_add_hash_chain_storage_test.php'))->up();
        $this->assertSame($before, DB::table('lab_tests')->orderBy('id')->get()->toJson());
        $tests->approve($test['id']);
        $plan = (new LabCertification)->plan(HashChainPackages::REPO);
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
    }

    public function test_the_zero_paid_reference_cannot_escape_its_own_kind_slug_or_runtime(): void
    {
        $test = (new LabTests)->findBySlug(HashChainBrief::SLUG);
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HashChainRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        foreach ([['kind' => 'site'], ['slug' => 'other-test']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors($lane, array_replace($test, $change)));
        }
        foreach ([['runtime' => 'node'], ['builder' => 'model', 'model' => 'claude-sonnet-5'], ['reference' => 'kit-v1']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $test));
        }
    }

    public function test_the_checker_and_database_name_guard_have_independent_negative_controls(): void
    {
        foreach (['check_hash_chain_checks.php', 'check_hash_chain_database_guard.php'] as $file) {
            $process = Process::run([PHP_BINARY, base_path('tests/Support/'.$file)]);
            $this->assertSame(0, $process->exitCode(), $process->output().$process->errorOutput());
            $this->assertTrue(json_decode($process->output(), true, flags: JSON_THROW_ON_ERROR)['ok']);
        }
    }

    public function test_a_plausible_matrix_with_a_nonzero_process_exit_is_not_clean(): void
    {
        $matrix = HashChainEvidence::matrix();
        $this->assertSame([], HashChainChecks::evaluate($matrix, HashChainEvidence::candidate(), 0)['failures']);
        $this->assertContains('driver', array_column(HashChainChecks::evaluate($matrix, HashChainEvidence::candidate(), 9)['failures'], 'check'));
    }

    public function test_the_host_key_and_manifest_bind_the_exact_candidate_and_no_framework(): void
    {
        $record = HashChainEvidence::candidate() + ['path' => '/isolated/selected'];
        $package = ['name' => HashChainPackages::NAME, 'require' => ['php' => '^8.4', 'ext-json' => '*']];
        $manifest = HashChainHost::manifest($record, $package);
        $this->assertSame(['php' => '^8.4', HashChainPackages::NAME => '0.1.0'], $manifest['require']);
        $this->assertSame($record['commit'], $manifest['repositories'][0]['package']['dist']['reference']);
        $this->assertNotSame(HashChainHost::inputKey($record, $package, 'driver'), HashChainHost::inputKey(array_replace($record, ['commit' => str_repeat('d', 40)]), $package, 'driver'));
        $this->assertNotSame(HashChainHost::inputKey($record, $package, 'driver'), HashChainHost::inputKey($record, $package, 'changed driver'));
    }

    public function test_model_or_failed_reports_never_earn_hash_chain_credit(): void
    {
        $method = new ReflectionMethod(RunLaneJob::class, 'used');
        $this->assertSame([], $method->invoke(new RunLaneJob(0), ['instrument' => HashChainRunner::KIND], ['structural' => ['outcome' => 'fail']]));
        $bad = $method->invoke(new RunLaneJob(0), ['instrument' => HashChainRunner::KIND], ['structural' => ['outcome' => 'pass']]);
        $this->assertArrayHasKey('error', $bad);
        $this->assertStringContainsString('complete selected-candidate database receipt', $bad['error']);
    }

    public function test_settlement_rechecks_the_saved_matrix_and_installed_source_bytes(): void
    {
        $root = $this->ownedRoot();
        $host = $root.'/host';
        $selected = $root.'/selected';
        $vendor = $host.'/vendor/'.HashChainPackages::NAME;
        File::ensureDirectoryExists($vendor.'/src');
        File::ensureDirectoryExists($host.'/vendor/composer');
        File::ensureDirectoryExists($selected);
        File::ensureDirectoryExists($root.'/run');
        $files = [];
        foreach (['src/CanonicalJson.php', 'src/HashChain.php'] as $file) {
            $bytes = '<?php // Unit transport only, not native execution.';
            File::put($vendor.'/'.$file, $bytes);
            $files[$file] = hash('sha256', $bytes);
        }
        $candidate = array_replace(HashChainEvidence::candidate(), ['kind' => 'composer', 'path' => $selected, 'files' => $files]);
        $package = ['name' => HashChainPackages::NAME, 'version' => '0.1.0',
            'dist' => ['type' => 'path', 'url' => $selected, 'reference' => $candidate['commit']]];
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            File::put($host.'/'.$file, json_encode(['packages' => [$package]], JSON_THROW_ON_ERROR));
        }
        File::put($host.'/lab-candidates.json', json_encode([HashChainPackages::REPO => $candidate], JSON_THROW_ON_ERROR));
        File::put($host.'/'.HashChainHost::MARKER, json_encode(['candidate' => $candidate], JSON_THROW_ON_ERROR));
        File::put($root.'/run/hash-chain-result.json', json_encode(HashChainEvidence::matrix($candidate), JSON_THROW_ON_ERROR));
        $this->assertSame($candidate['commit'], HashChainUsage::collect($host, $root.'/run', 0)[0]['reference']);
        File::append($vendor.'/src/HashChain.php', "\n// changed bytes");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('installed source bytes differ');
        HashChainUsage::collect($host, $root.'/run', 0);
    }

    public function test_the_runner_preserves_native_exit_and_refuses_to_overwrite_evidence(): void
    {
        $root = $this->ownedRoot();
        File::ensureDirectoryExists($root.'/host/app');
        File::put($root.'/host/app/run-capture.php', '<?php $job=json_decode(file_get_contents($argv[1]),true); file_put_contents($job["run_dir"]."/hash-chain-result.json",'.var_export(json_encode(HashChainEvidence::matrix(), JSON_THROW_ON_ERROR), true).'); exit(17);');
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.hash_chain.postgres_bin' => '',
            'lab.hash_chain.postgres_admin' => ['password' => 'unit-only-private-transport']]);
        $host = ['dir' => $root.'/host', 'candidate' => HashChainEvidence::candidate()];
        $capture = (new HashChainRunner)->capture($host, $root.'/capture');
        $this->assertSame(17, $capture['exit']);
        foreach (File::files($root.'/capture') as $file) {
            $this->assertStringNotContainsString('unit-only-private-transport', File::get($file->getPathname()));
        }
        $this->assertNotEmpty(HashChainChecks::evaluate($capture['matrix'], $host['candidate'], $capture['exit'])['failures']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Existing hash-chain capture evidence');
        (new HashChainRunner)->capture($host, $root.'/capture');
    }

    public function test_cleanup_runs_even_if_the_capture_process_cannot_be_constructed(): void
    {
        $root = $this->ownedRoot();
        config(['lab.hash_chain.postgres_bin' => '', 'lab.hash_chain.postgres_admin' => [], 'lab.hash_chain.timeout' => -1]);
        try {
            (new HashChainRunner)->capture(['dir' => $root, 'candidate' => HashChainEvidence::candidate()], $root.'/capture');
            $this->fail('The process must reject a negative timeout.');
        } catch (\InvalidArgumentException) {
            $cleanup = json_decode(File::get($root.'/capture/hash-chain-postgres.json'), true, flags: JSON_THROW_ON_ERROR)['cleanup'];
            $this->assertFalse($cleanup['created']);
            $this->assertNull($cleanup['database']);
            $this->assertFalse($cleanup['terminated_other_sessions']);
        }
    }

    public function test_the_public_job_refuses_missing_provenance_and_exposes_its_receipts(): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug(HashChainBrief::SLUG);
        $tests->approveAsAgent($row['id'], 'test', 'Private SQLite only');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => HashChainRunner::REFERENCE]], reviewPolicy: 'checks');
        $id = $run['lanes'][0]['id'];
        $runner = new class extends HashChainRunner
        {
            public int $calls = 0;

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                $this->calls++;

                return new KitSiteReport($test, Verdict::pass('Plausible report without its provenance.'),
                    ['cost_usd' => 0], ['instrument' => HashChainRunner::KIND], HashChainRunner::KIND);
            }
        };
        $this->app->instance(HashChainRunner::class, $runner);
        $this->app->bind(SiteLabRunner::class, static fn () => throw new RuntimeException('Hash-chain must not reach the page runner.'));
        $root = $this->ownedRoot();
        config(['lab.kit_site.root' => $root]);
        File::ensureDirectoryExists($root.'/runs/lane-'.$id);
        File::ensureDirectoryExists($root.'/runs/lane-'.$id.'/sqlite-text');
        foreach (['hash-chain-result.json', 'hash-chain-postgres.json', 'hash-chain-driver.log', 'sqlite-text/chain.sqlite'] as $file) {
            File::put($root.'/runs/lane-'.$id.'/'.$file, '{}');
        }
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame(1, $runner->calls);
        $this->assertSame('failed', $lane->status);
        $this->assertFalse(json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR)['clean']);
        $this->assertArrayHasKey('error', json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR));
        $artifacts = KitRunArtifacts::forLane($id);
        $this->assertNotNull($artifacts);
        $this->assertSame([], $artifacts['unclassified']);
        $this->assertSame(['hash-chain-driver.log', 'hash-chain-postgres.json', 'hash-chain-result.json', 'sqlite-text/chain.sqlite'], array_column($artifacts['files'], 'path'));
    }

    private function ownedRoot(): string
    {
        $root = storage_path('framework/testing/hash-chain-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root);
        $this->beforeApplicationDestroyed(static function () use ($root): void {
            $resolved = realpath($root);
            if ($resolved !== false && dirname($resolved) === realpath(storage_path('framework/testing')) && ! is_link($root)) {
                File::deleteDirectory($root);
            }
        });

        return $root;
    }
}
