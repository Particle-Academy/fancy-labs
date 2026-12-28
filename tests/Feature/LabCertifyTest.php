<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\CertificateGit;
use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\CertifiedPackages;
use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\LabKeys;
use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\Support\CertifyWorkerCleanup;
use Tests\Support\CertifyWorkerProtocol;
use Tests\Support\CertifyWorkerWatchdog;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;
use Throwable;

/**
 * `lab:certify` issues a signed certificate ONLY when every lab test defined for
 * a package has a passing, visible run on exactly the commit being certified.
 *
 * The strict rule (owner, 2026-11-10): a package with no lab tests gets no
 * certificate, and therefore no release.
 */
final class LabCertifyTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private const OTHER = 'ffffffffffffffffffffffffffffffffffffffff';

    private string $dir;

    private string $publicKey;

    /** @var list<NativeProcess> */
    private array $lastWorkers = [];

    private bool $safeToDelete = true;

    private bool $retainFixture = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seeded = [
            'benchmark' => (new Benchmarks)->find('charlotte-website'),
            // charlotte-website bundles the ONE-PAGE briefs; whole-kit site
            // tests (kind `site`) are charlotte-full-kit's.
            'sites' => DB::table('lab_tests')->where('lab', 'sites')->where('kind', 'page')->where('status', 'approved')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        ];

        // The migrations seed the built-in briefs. Every case here builds the
        // exact suite it is about, so nothing seeded can satisfy or block it.
        DB::table('lab_lane_activities')->delete();
        DB::table('lab_lanes')->delete();
        DB::table('lab_runs')->delete();
        DB::table('lab_test_lanes')->delete();
        DB::table('lab_tests')->delete();

        DB::table('lab_benchmark_tests')->delete();
        DB::table('lab_benchmarks')->delete();

        $pair = sodium_crypto_sign_keypair();
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->remote = new LabCertificateRemote(storage_path('framework/testing/lab-certificates-'.bin2hex(random_bytes(4))));
        $this->dir = $this->remote->clone;

        config(['lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair))]);
    }

    protected function tearDown(): void
    {
        if ($this->safeToDelete && ! $this->retainFixture) {
            $this->remote->remove();
        } else {
            fwrite(STDERR, 'Retained private certificate fixture: '.$this->remote->root.PHP_EOL);
        }

        parent::tearDown();
    }

    private LabCertificateRemote $remote;

    /** @var array{benchmark: array<string,mixed>|null, sites: list<int>} */
    private array $seeded;

    public function test_a_package_with_no_lab_tests_is_refused_as_having_no_lab_suite(): void
    {
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('no lab suite')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->dir.'/holy-sheet/2.11.0.json');
    }

    public function test_a_package_the_lab_does_not_test_at_all_is_refused_as_having_no_lab_suite(): void
    {
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.7.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('no lab suite')
            ->assertFailed();
    }

    public function test_a_test_that_never_ran_on_the_commit_is_named(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();
    }

    public function test_a_pass_on_a_different_commit_does_not_count(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::OTHER);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();
    }

    public function test_a_failed_latest_run_on_the_commit_is_named_as_failed(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $this->settledRun($test, 'failed', self::COMMIT);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} failed")
            ->assertFailed();
    }

    public function test_an_unjudged_run_is_not_a_pass(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'unjudged', self::COMMIT);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} failed")
            ->assertFailed();
    }

    public function test_a_run_that_is_not_visible_in_the_lab_does_not_count(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        // No defined lane: the run happened off the side, and the test's page
        // would still read "never run".
        $this->settledRun($test, 'clean', self::COMMIT, linked: false);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();
    }

    public function test_a_run_on_another_runtime_does_not_certify_this_package(): void
    {
        // The node lane writes through holy-sheet-js; a pass there says nothing
        // about the PHP package.
        $test = $this->approvedWorkbook('Quarterly revenue', [['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-haiku-5-5']]);
        $this->settledRun($test, 'clean', self::COMMIT, runtime: 'node', writer: '@particle-academy/holy-sheet');

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('no lab suite')
            ->assertFailed();

        $this->artisan('lab:certify', ['package' => 'holy-sheet-js', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->assertSuccessful();

        $cert = $this->certificate('holy-sheet-js', '2.11.0');
        $this->assertSame('npm', $cert['ecosystem']);
    }

    public function test_every_failing_test_is_named_not_only_the_first(): void
    {
        $a = $this->approvedWorkbook('Quarterly revenue');
        $b = $this->approvedWorkbook('Budget vs actual');
        $this->settledRun($b, 'failed', self::COMMIT);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$a['key']} never run on ".self::COMMIT)
            ->expectsOutputToContain("test {$b['key']} failed")
            ->assertFailed();
    }

    public function test_every_test_passing_on_the_commit_issues_a_signed_certificate(): void
    {
        $a = $this->approvedWorkbook('Quarterly revenue');
        $b = $this->approvedWorkbook('Budget vs actual', [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $runA = $this->settledRun($a, 'clean', self::COMMIT);
        $runB = $this->settledRun($b, 'clean', self::COMMIT, builder: 'reference');

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => strtoupper(self::COMMIT)])
            ->expectsOutputToContain('published: Particle-Academy/lab-certificates holy-sheet/2.11.0.json')
            ->assertSuccessful();

        $cert = $this->certificate('holy-sheet', '2.11.0');
        $this->assertSame($cert, $this->remote->published('holy-sheet', '2.11.0'), 'What was signed is what the remote holds.');

        $this->assertSame(
            // known_red: every known-red brief the certificate did NOT rest on (owner, 2026-11-11).
            // judged: which verdicts a lane had to pass (JudgingPolicy; owner, 2026-11-12).
            // key_id: which lab key signed it (key rotation, 2026-11-18).
            ['benchmarks', 'commit', 'ecosystem', 'issued_at', 'judged', 'key_id', 'known_red', 'lab_commit', 'model_lanes', 'package', 'paid_runs', 'signature', 'tests', 'v', 'version'],
            $this->sortedKeys($cert),
        );
        $this->assertSame('full', $cert['judged']);
        $this->assertSame([], $cert['benchmarks']);
        $this->assertSame(1, $cert['v']);
        $this->assertSame('holy-sheet', $cert['package']);
        $this->assertSame('packagist', $cert['ecosystem']);
        $this->assertSame('2.11.0', $cert['version']);
        $this->assertSame(self::COMMIT, $cert['commit']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $cert['lab_commit']);
        $this->assertSame([
            ['id' => $a['key'], 'result' => 'pass', 'run_id' => $runA],
            ['id' => $b['key'], 'result' => 'pass', 'run_id' => $runB],
        ], $cert['tests']);
        // One of the two cited runs had a model build it; the control did not.
        $this->assertSame(1, $cert['paid_runs']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $cert['issued_at']);

        $this->assertTrue(CertificateSigner::verify($cert, $this->publicKey));
    }

    public function test_the_signature_is_detached_and_covers_every_other_field(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])->assertSuccessful();

        $cert = $this->certificate('holy-sheet', '2.11.0');
        $unsigned = $cert;
        unset($unsigned['signature']);

        $this->assertTrue(sodium_crypto_sign_verify_detached(
            base64_decode($cert['signature'], true),
            CertificateSigner::canonical($unsigned),
            $this->publicKey,
        ));

        foreach (['commit' => self::OTHER, 'version' => '2.11.1', 'package' => 'holy-sheet-js', 'paid_runs' => 0] as $field => $value) {
            $tampered = $cert;
            $tampered[$field] = $value;
            $this->assertFalse(CertificateSigner::verify($tampered, $this->publicKey), "Changing {$field} must break the signature.");
        }
    }

    public function test_canonical_json_sorts_keys_at_every_depth_and_escapes_like_javascript(): void
    {
        $this->assertSame(
            '{"a":[{"x":1,"y":"a/b"}],"b":"caf'."\u{e9}".' '."\u{2028}".'","c":"q\"t"}',
            CertificateSigner::canonical(['c' => 'q"t', 'b' => "caf\u{e9} \u{2028}", 'a' => [['y' => 'a/b', 'x' => 1]]]),
        );
    }

    public function test_a_run_on_a_stale_revision_of_the_test_does_not_count(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT, digest: str_repeat('0', 64));

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();
    }

    public function test_drafts_are_not_part_of_the_suite(): void
    {
        $tests = new LabTests;
        $tests->draft(new TestSpec(lab: 'documents', title: 'Draft', brief: 'b', structural: 's', semantic: 'm', kind: 'workbook'), 'operator');

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('no lab suite')
            ->assertFailed();
    }

    public function test_a_builder_package_needs_a_model_built_run(): void
    {
        // charlotte BUILDS the page. A reference control never calls it, so a
        // control passing says nothing about charlotte.
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Bakery', brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'operator');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $tests->requestApproval($test['id']);
        $test = $tests->approve($test['id']);

        $stack = ['runtime' => 'php',
            'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.8.1', 'reference' => self::COMMIT],
            'builder' => ['name' => 'particle-academy/charlotte', 'version' => 'v0.3.0', 'reference' => self::COMMIT]];
        $this->settledRun($test, 'clean', self::COMMIT, builder: 'reference', stack: $stack);

        $this->artisan('lab:certify', ['package' => 'charlotte', 'version' => '0.4.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();

        $this->settledRun($test, 'clean', self::COMMIT, stack: $stack);
        $this->artisan('lab:certify', ['package' => 'charlotte', 'version' => '0.4.0', 'commit' => self::COMMIT])->assertSuccessful();
        $this->assertSame(1, $this->certificate('charlotte', '0.4.0')['paid_runs']);
    }

    public function test_it_refuses_without_a_signing_key_and_never_writes_an_unsigned_certificate(): void
    {
        config(['lab.certify.secret_key' => null]);
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('LAB_CERT_SECRET_KEY')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->dir.'/holy-sheet/2.11.0.json');
    }

    public function test_it_refuses_a_malformed_commit_or_version(): void
    {
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => 'abc123'])
            ->expectsOutputToContain('full 40-character')
            ->assertFailed();

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => 'v2.11', 'commit' => self::COMMIT])
            ->expectsOutputToContain('version')
            ->assertFailed();

        $this->artisan('lab:certify', ['package' => '../escape', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->assertFailed();
    }

    public function test_every_mapped_package_names_a_lab_runtime_and_a_stack_role(): void
    {
        foreach (CertifiedPackages::all() as $repo => $entry) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $repo);
            $this->assertContains($entry['ecosystem'], ['packagist', 'npm', 'pypi', 'crates']);
            $this->assertContains($entry['lab'], [TestSpec::LAB_DOCUMENTS, TestSpec::LAB_FLOW, TestSpec::LAB_SITES]);
            $this->assertContains($entry['role'], ['writer', 'engine', 'tools', 'builder']);
        }
    }

    // ------------------------------------------------------- benchmarks + used

    public function test_a_package_a_run_used_is_covered_and_its_benchmark_is_certified_whole(): void
    {
        // react-fancy is declared by no lane. The site run USED it, at the
        // commit, so it is covered; and the site benchmark it belongs to is
        // certified whole, so the other site test must be green too.
        $a = $this->approvedSite('Bakery');
        $b = $this->approvedSite('Law firm');
        (new Benchmarks)->save('site', 'A website', [$a['id'], $b['id']]);

        $runA = $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT], ['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::OTHER]));
        $runB = $this->settledRun($b, 'clean', self::OTHER, stack: $this->used(['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::OTHER]));

        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.8.0', 'commit' => self::COMMIT])->assertSuccessful();

        $cert = $this->certificate('react-fancy', '6.8.0');
        $this->assertSame('npm', $cert['ecosystem']);
        $this->assertSame(['site'], $cert['benchmarks']);
        $this->assertSame([$runA, $runB], array_column($cert['tests'], 'run_id'));

        // The other member goes red: the benchmark no longer certifies anything.
        $this->settledRun($b, 'failed', self::OTHER, stack: $this->used(['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::OTHER]));
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.8.1', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$b['key']} (benchmark site) failed")
            ->assertFailed();
    }

    public function test_a_package_no_run_used_and_nothing_declares_has_no_lab_suite(): void
    {
        $a = $this->approvedSite('Bakery');
        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::COMMIT]));

        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.8.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('no lab suite')
            ->assertFailed();
    }

    public function test_historical_coverage_survives_a_later_run_without_the_package(): void
    {
        $a = $this->approvedSite('Bakery');
        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::COMMIT]));

        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame([$a['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.8.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('did not record')
            ->assertFailed();
    }

    public function test_historical_usage_with_missing_ecosystem_still_covers_the_package(): void
    {
        $test = $this->approvedSite('Incomplete legacy package record');
        $this->settledRun($test, 'clean', self::COMMIT, stack: ['used' => [['repo' => 'react-fancy', 'reference' => self::COMMIT]]]);
        $this->settledRun($test, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $this->settledRun($test, 'failed', self::COMMIT, stack: ['used' => []]);
        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertSame('npm', $plan['ecosystem']);
    }

    public function test_missing_ecosystem_retains_coverage_but_cannot_certify_as_fresh_evidence(): void
    {
        $test = $this->approvedSite('Incomplete measurement');
        $this->settledRun($test, 'clean', self::COMMIT, stack: ['used' => [['repo' => 'react-fancy', 'reference' => self::COMMIT]]]);
        $this->assertCount(1, (new LabCertification)->plan('react-fancy')['tests']);
        $result = (new LabCertification)->evaluate('react-fancy', '6.29.1', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString('never run on', implode(' ', $result['refusals']));
    }

    public function test_failed_empty_use_cannot_erase_test_105_or_reuse_its_earlier_pass(): void
    {
        $test = $this->approvedSite('Test105 job-board');
        $companion = $this->approvedSite('Jobs companion');
        (new Benchmarks)->save('laravel-jobs', 'Jobs', [$test['id'], $companion['id']]);
        $this->settledRun($test, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $failed = $this->settledRun($test, 'failed', self::COMMIT, stack: ['used' => []]);
        $this->settledRun($companion, 'clean', self::OTHER, stack: ['used' => []]);
        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame(['laravel-jobs'], $plan['benchmarks']);
        $this->assertSame([$test['id'], $companion['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $before = $this->remote->count();
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.29.1', 'commit' => self::COMMIT])
            ->expectsOutputToContain("run {$failed}")
            ->assertFailed();
        $this->assertSame($before, $this->remote->count());
        $this->assertNull($this->remote->published('react-fancy', '6.29.1'));
    }

    public function test_amended_test_113_inherits_test_98_coverage_but_not_its_pass(): void
    {
        $old = $this->approvedSite('Test98 template builder');
        (new Benchmarks)->save('template-builder', 'Templates', [$old['id']]);
        $this->settledRun($old, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $tests = new LabTests;
        $new = $tests->amend($old['id'], new TestSpec(lab: 'sites', title: 'Test113 template builder', brief: 'Updated brief.', structural: 's', semantic: 'm', kind: 'site'), 'Candidate coverage amendment');
        $tests->requestApproval($new['id']);
        $new = $tests->approve($new['id']);
        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame([$new['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertSame(['template-builder'], $plan['benchmarks']);
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.29.1', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$new['key']} (benchmark template-builder) never run on ".self::COMMIT)
            ->assertFailed();
        $run = $this->settledRun($new, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $result = (new LabCertification)->evaluate('react-fancy', '6.29.1', self::COMMIT);
        $this->assertSame([], $result['refusals']);
        $this->assertSame([$run], array_column($result['certificate']['tests'], 'run_id'));
    }

    public function test_superseding_approved_test_inherits_historical_coverage(): void
    {
        $old = $this->approvedSite('Former test');
        $this->settledRun($old, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $new = $this->approvedSite('Replacement test');
        (new LabTests)->supersedeBy($old['id'], $new['id'], 'Replace host', 'test');
        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame([$new['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertNull((new LabCertification)->evaluate('react-fancy', '6.29.1', self::COMMIT)['certificate']);
    }

    public function test_plan_is_read_only_even_when_it_would_certify_without_a_signing_key(): void
    {
        $test = $this->approvedWorkbook('Plan only');
        $this->settledRun($test, 'clean', self::COMMIT);
        config(['lab.certify.secret_key' => null]);
        $before = $this->remote->count();
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT, '--plan' => true])
            ->expectsOutputToContain('PLAN')
            ->expectsOutputToContain($test['key'])
            ->doesntExpectOutputToContain('CERTIFIED')
            ->assertSuccessful();
        $this->assertSame($before, $this->remote->count());
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_plan_refusal_names_missing_requirements_and_never_publishes(): void
    {
        $test = $this->approvedWorkbook('Missing current evidence');
        config(['lab.certify.secret_key' => null]);
        $before = $this->remote->count();
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT, '--plan' => true])
            ->expectsOutputToContain('PLAN')
            ->expectsOutputToContain("test {$test['key']} never run on ".self::COMMIT)
            ->assertFailed();
        $this->assertSame($before, $this->remote->count());
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_unmeasured_failure_is_not_hidden_by_a_later_explicit_other_commit(): void
    {
        $test = $this->approvedSite('Uncertain evidence between candidates');
        $this->settledRun($test, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::COMMIT]));
        $unknown = $this->settledRun($test, 'failed', self::COMMIT, stack: ['used' => []]);
        $this->settledRun($test, 'clean', self::OTHER, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', self::OTHER]));
        $result = (new LabCertification)->evaluate('react-fancy', '6.29.1', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString("run {$unknown}", implode(' ', $result['refusals']));
    }

    public function test_transitive_amendments_keep_coverage_in_the_records_report(): void
    {
        $test = $this->approvedSite('Original inherited coverage');
        $this->settledRun($test, 'clean', self::COMMIT, stack: $this->used(['custom-runtime', 'npm', '@particle-academy/custom-runtime', self::COMMIT]));
        $tests = new LabTests;
        for ($revision = 2; $revision <= 3; $revision++) {
            $test = $tests->amend($test['id'], new TestSpec(lab: 'sites', title: 'Revision '.$revision, brief: 'Updated.', structural: 's', semantic: 'm', kind: 'page'), 'Revision chain');
            $tests->requestApproval($test['id']);
            $test = $tests->approve($test['id']);
        }
        $plan = (new LabCertification)->plan('custom-runtime');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $rows = collect((new CoverageReport(new LabCertification))->rows([]))->keyBy('package');
        $this->assertSame(1, $rows['custom-runtime']['tests_required']);
        $this->assertStringContainsString('inherited', $rows['custom-runtime']['covered_because']);
    }

    public function test_cyclic_lineage_refuses_certification_instead_of_losing_requirements(): void
    {
        $test = $this->approvedSite('Broken ancestry');
        DB::table('lab_tests')->where('id', $test['id'])->update(['supersedes_id' => $test['id']]);
        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.29.1', 'commit' => self::COMMIT, '--plan' => true])
            ->expectsOutputToContain('cyclic test lineage')->assertFailed();
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_plan_json_is_unsigned_and_contains_the_current_requirements(): void
    {
        $test = $this->approvedWorkbook('Machine-readable plan');
        config(['lab.certify.secret_key' => null]);
        $exit = Artisan::call('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT, '--plan' => true, '--json' => true]);
        $plan = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertSame('plan', $plan['mode']);
        $this->assertFalse($plan['signed']);
        $this->assertFalse($plan['published']);
        $this->assertSame([$test['key']], array_column($plan['requirements'], 'test'));
        $this->assertNotEmpty($plan['refusals']);
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_withdrawal_audit_is_visible_on_the_certificate_records_page(): void
    {
        $this->withoutVite();
        $test = $this->approvedWorkbook('Visible withdrawal');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Required test omitted'])->assertSuccessful();
        $keys = $this->remote->root.'/keys.json';
        LabKeys::forSingleKey($this->publicKey)->write($keys);
        config(['lab.certify.keys_path' => $keys]);
        $props = $this->get('/records/certificates')->assertOk()->viewData('page')['props'];
        $this->assertCount(0, $props['certificates']);
        $this->assertCount(1, $props['revocations']);
        $record = $props['revocations'][0];
        $this->assertSame('Required test omitted', $record['reason']);
        $this->assertSame(self::COMMIT, $record['commit']);
        $this->assertTrue($record['verifies']);
        $this->assertTrue($record['path_matches']);
        $this->assertFalse($record['active_certificate_present']);
        $this->assertArrayHasKey('lab:certify-revoke', CliSurfaces::COMMANDS);
    }

    public function test_a_benchmark_declaring_a_package_needs_runs_that_show_it_at_the_commit(): void
    {
        $a = $this->approvedSite('Bakery');
        (new Benchmarks)->save('kit-site', 'Whole kit', [$a['id']], ['fancy-inertia']);
        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['fancy-cms', 'packagist', 'particle-academy/fancy-cms', self::COMMIT]));

        $this->artisan('lab:certify', ['package' => 'fancy-inertia', 'version' => '0.15.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$a['key']} (benchmark kit-site) never run on ".self::COMMIT)
            ->assertFailed();

        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['fancy-inertia', 'npm', '@particle-academy/fancy-inertia', self::COMMIT]));
        $this->artisan('lab:certify', ['package' => 'fancy-inertia', 'version' => '0.15.0', 'commit' => self::COMMIT])->assertSuccessful();
    }

    public function test_revoke_removes_active_certificate_and_publishes_a_signed_audit(): void
    {
        $test = $this->approvedWorkbook('Revoke false evidence');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $original = (string) file_get_contents($this->dir.'/holy-sheet/2.11.0.json');
        $exit = Artisan::call('lab:certify-revoke', $arguments + ['--reason' => 'Coverage gate omitted a required test.']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('REVOKED', $output);
        $this->assertNull($this->remote->published('holy-sheet', '2.11.0'));
        $path = 'holy-sheet/revocations/2.11.0-'.hash('sha256', $original).'.json';
        $audit = $this->remote->publishedFile($path);
        $this->assertNotNull($audit);
        $this->assertSame('certificate-revocation', $audit['kind']);
        $this->assertTrue($audit['revoked']);
        $this->assertSame(self::COMMIT, $audit['commit']);
        $this->assertSame(hash('sha256', $original), $audit['certificate_sha256']);
        $this->assertSame('Coverage gate omitted a required test.', $audit['reason']);
        $this->assertTrue(CertificateSigner::verify($audit, $this->publicKey));
        $this->assertFileDoesNotExist($this->dir.'/holy-sheet/2.11.0.json');

        // A fresh required test must be evaluated, not the withdrawn test list.
        $added = $this->approvedWorkbook('Newly required after revocation');
        $this->artisan('lab:certify', $arguments)
            ->expectsOutputToContain("test {$added['key']} never run on ".self::COMMIT)
            ->assertFailed();
        $this->assertNull($this->remote->published('holy-sheet', '2.11.0'));
        $this->settledRun($added, 'clean', self::COMMIT);
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $this->assertSame(self::COMMIT, $this->remote->published('holy-sheet', '2.11.0')['commit']);
        $this->assertSame([$test['key'], $added['key']], array_column($this->remote->published('holy-sheet', '2.11.0')['tests'], 'id'));
        $this->assertSame($audit, $this->remote->publishedFile($path), 'Re-evaluation never erases the revocation audit.');
    }

    public function test_revoke_refuses_a_wrong_commit_and_missing_reason_without_mutation(): void
    {
        $test = $this->approvedWorkbook('Revoke exact commit only');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $original = $this->remote->published('holy-sheet', '2.11.0');
        $before = $this->remote->count();
        $this->artisan('lab:certify-revoke', array_replace($arguments, ['commit' => self::OTHER, '--reason' => 'Wrong target']))->assertFailed();
        $this->artisan('lab:certify-revoke', $arguments)->assertFailed();
        $this->assertSame($before, $this->remote->count());
        $this->assertSame($original, $this->remote->published('holy-sheet', '2.11.0'));
    }

    public function test_revoke_push_failure_never_reports_success_or_removes_remote_certificate(): void
    {
        $test = $this->approvedWorkbook('Revoke publication fails');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $original = $this->remote->published('holy-sheet', '2.11.0');
        $this->remote->rejectPushes();
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Bad evidence'])
            ->doesntExpectOutputToContain('REVOKED')
            ->assertFailed();
        $this->assertSame($original, $this->remote->published('holy-sheet', '2.11.0'));
        $this->assertFileExists($this->dir.'/holy-sheet/2.11.0.json');
    }

    public function test_revoke_binds_the_remote_blob_not_checkout_line_endings(): void
    {
        $test = $this->approvedWorkbook('Remote certificate bytes');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $target = $this->remote->bareTarget();
        $blob = new NativeProcess($target->command(['cat-file', 'blob', 'main:holy-sheet/2.11.0.json']), $target->root(), $target->environment());
        $blob->mustRun();
        $digest = hash('sha256', $blob->getOutput());
        $converted = false;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$converted): void {
            $path = $this->dir.'/holy-sheet/2.11.0.json';
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'reset' && $real->isSuccessful() && is_file($path)) {
                file_put_contents($path, str_replace("\n", "\r\n", str_replace("\r\n", "\n", (string) file_get_contents($path))));
                $converted = true;
            }
        });
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Withdraw exact remote blob'])->assertSuccessful();
        $this->assertTrue($converted);
        $record = $this->remote->publishedFile('holy-sheet/revocations/2.11.0-'.$digest.'.json');
        $this->assertSame($digest, $record['certificate_sha256'] ?? null);
    }

    public function test_revoke_failure_before_staging_leaves_no_unpublished_audit(): void
    {
        $test = $this->approvedWorkbook('Stage refusal');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        Process::fake(function (PendingProcess $pending) {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'add') {
                return Process::result(errorOutput: 'injected staging failure', exitCode: 1);
            }
            $real = new NativeProcess($pending->command, $pending->path, $pending->environment, timeout: 30);
            $real->run();

            return new ProcessResult($real);
        });
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Staging fails'])
            ->doesntExpectOutputToContain('REVOKED')->assertFailed();
        $this->assertNotNull($this->remote->published('holy-sheet', '2.11.0'));
        $this->assertFileExists($this->dir.'/holy-sheet/2.11.0.json');
        $this->assertSame([], glob($this->dir.'/holy-sheet/revocations/*.json') ?: []);
    }

    public function test_revoke_refuses_a_certificate_changed_by_a_concurrent_publisher(): void
    {
        $test = $this->approvedWorkbook('Concurrent conflicting certificate');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $changed = false;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$changed): void {
            if (! $changed && CertifyWorkerProtocol::gitOperation($pending->command) === 'add' && $real->isSuccessful()) {
                $changed = true;
                $this->rewriteRemote('holy-sheet/2.11.0.json', static function (array $record): array {
                    $record['commit'] = self::OTHER;

                    return $record;
                });
            }
        });
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Do not delete a new certificate'])
            ->expectsOutputToContain('exact package/version/commit')->assertFailed();
        $this->assertTrue($changed);
        $this->assertSame(self::OTHER, $this->remote->published('holy-sheet', '2.11.0')['commit']);
    }

    public function test_revoke_retries_a_non_fast_forward_and_preserves_other_certificates(): void
    {
        $test = $this->approvedWorkbook('Revoke races with another release');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $raced = false;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$raced): void {
            if (! $raced && CertifyWorkerProtocol::gitOperation($pending->command) === 'add' && $real->isSuccessful()) {
                $raced = true;
                $this->rewriteRemote('other/1.0.0.json', fn (): array => ['commit' => self::OTHER]);
            }
        });
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Incomplete evidence'])->assertSuccessful();
        $this->assertTrue($raced);
        $this->assertNull($this->remote->published('holy-sheet', '2.11.0'));
        $this->assertSame(self::OTHER, $this->remote->published('other', '1.0.0')['commit']);
    }

    public function test_revoke_readback_refuses_a_remote_that_reintroduces_the_certificate(): void
    {
        $test = $this->approvedWorkbook('Revoke remote readback');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $pushes = 0;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$pushes): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful()) {
                $pushes++;
                $this->bareGit(['update-ref', 'refs/heads/main', 'main^']);
            }
        });
        $this->artisan('lab:certify-revoke', $arguments + ['--reason' => 'Missing gate'])
            ->expectsOutputToContain('NOT revoked')
            ->doesntExpectOutputToContain('REVOKED')
            ->assertFailed();
        $this->assertSame(3, $pushes);
        $this->assertNotNull($this->remote->published('holy-sheet', '2.11.0'));
    }

    public function test_a_registry_install_with_no_commit_covers_but_cannot_certify(): void
    {
        $a = $this->approvedSite('Bakery');
        $this->settledRun($a, 'clean', self::COMMIT, stack: $this->used(['react-fancy', 'npm', '@particle-academy/react-fancy', null]));

        $this->artisan('lab:certify', ['package' => 'react-fancy', 'version' => '6.8.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain("test {$a['key']} never run on ".self::COMMIT)
            ->assertFailed();
    }

    public function test_a_failed_push_refuses_and_leaves_nothing_behind(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $before = $this->remote->count();
        $this->remote->rejectPushes();

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('was NOT published')
            ->assertFailed();

        $this->assertNull($this->remote->published('holy-sheet', '2.11.0'));
        $this->assertSame($before, $this->remote->count());
        $this->assertFileDoesNotExist($this->dir.'/holy-sheet/2.11.0.json', 'An unpublished certificate must not sit in the clone looking issued.');
    }

    public function test_remote_readback_refuses_successful_pushes_that_lose_the_certificate(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $pushes = 0;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$pushes): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful()) {
                $pushes++;
                $this->bareGit(['update-ref', 'refs/heads/main', 'main^']);
            }
        });

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('was NOT published')
            ->doesntExpectOutputToContain('CERTIFIED')
            ->assertFailed();
        $this->assertGreaterThanOrEqual(1, $pushes);
        $this->assertLessThanOrEqual(3, $pushes, 'Race recovery is bounded.');
        $this->assertNull($this->remote->published('holy-sheet', '2.11.0'));
    }

    public function test_remote_readback_retries_a_lost_file_before_reporting_published(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $pushes = 0;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$pushes): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful() && ++$pushes === 1) {
                $this->bareGit(['update-ref', 'refs/heads/main', 'main^']);
            }
        });
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])->assertSuccessful();
        $this->assertSame(2, $pushes);
        $this->assertSame(self::COMMIT, $this->remote->published('holy-sheet', '2.11.0')['commit'] ?? null);
    }

    public function test_remote_readback_detects_different_signed_bytes_for_the_same_commit(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $pushes = 0;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$pushes): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful()) {
                $pushes++;
                // The same package/version/commit is not enough: the signature
                // and the evidence must be the bytes this invocation issued.
                $this->rewriteRemote('holy-sheet/2.11.0.json', function (array $certificate): array {
                    $certificate['signature'] = 'different-signature';

                    return $certificate;
                });
            }
        });
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])->assertFailed();
        $this->assertLessThanOrEqual(3, $pushes);
    }

    public function test_remote_readback_does_not_overwrite_a_conflicting_commit_on_retry(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful()) {
                $this->rewriteRemote('holy-sheet/2.11.0.json', function (array $certificate): array {
                    $certificate['commit'] = self::OTHER;

                    return $certificate;
                });
            }
        });
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('already holds holy-sheet/2.11.0.json')
            ->doesntExpectOutputToContain('CERTIFIED')
            ->assertFailed();
        $this->assertSame(self::OTHER, $this->remote->published('holy-sheet', '2.11.0')['commit']);
    }

    public function test_remote_readback_retries_a_non_fast_forward_without_losing_the_other_certificate(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $raced = false;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$raced): void {
            if (! $raced && CertifyWorkerProtocol::gitOperation($pending->command) === 'add' && $real->isSuccessful()) {
                $raced = true;
                $this->rewriteRemote('other/1.0.0.json', fn (): array => ['commit' => self::OTHER]);
            }
        });
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])->assertSuccessful();
        $this->assertTrue($raced);
        $this->assertSame(self::COMMIT, $this->remote->published('holy-sheet', '2.11.0')['commit'] ?? null);
        $this->assertSame(self::OTHER, $this->remote->published('other', '1.0.0')['commit'] ?? null);
    }

    public function test_remote_readback_no_diff_still_checks_an_absent_remote_file(): void
    {
        $this->freezeTime();
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $arguments = ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT];
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $removed = false;
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use (&$removed): void {
            if (! $removed && CertifyWorkerProtocol::gitOperation($pending->command) === 'diff'
                && array_slice($pending->command, -2) === ['--cached', '--quiet'] && $real->isSuccessful()) {
                $removed = true;
                $this->bareGit(['update-ref', 'refs/heads/main', 'main^']);
            }
        });
        $this->artisan('lab:certify', $arguments)->assertSuccessful();
        $this->assertTrue($removed, 'This must actually exercise the no-diff path.');
        $this->assertSame(self::COMMIT, $this->remote->published('holy-sheet', '2.11.0')['commit'] ?? null);
    }

    public function test_remote_readback_failure_after_push_does_not_report_certified(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $offline = $this->remote->bare.'-offline';
        $this->interceptGit(function (PendingProcess $pending, NativeProcess $real) use ($offline): void {
            if (CertifyWorkerProtocol::gitOperation($pending->command) === 'push' && $real->isSuccessful()) {
                rename($this->remote->bare, $offline);
            }
        });
        try {
            $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
                ->doesntExpectOutputToContain('CERTIFIED')
                ->expectsOutputToContain('not published')
                ->assertFailed();
        } finally {
            if (is_dir($offline)) {
                rename($offline, $this->remote->bare);
            }
        }
    }

    public function test_concurrent_certify_refuses_a_broken_clone_lock_and_reaps_both_workers(): void
    {
        try {
            $this->runConcurrentPublishers(brokenLock: true);
            $this->fail('A worker that skips the clone lock must not satisfy the race proof.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('B acquired the clone before A was released', $exception->getMessage());
        }
        $this->assertCount(2, $this->lastWorkers);
        foreach ($this->lastWorkers as $worker) {
            $this->assertFalse($worker->isRunning(), 'A failing barrier must reap every test worker.');
        }
    }

    public function test_concurrent_certify_keeps_both_certificates_in_the_shared_clone_and_remote(): void
    {
        $this->runConcurrentPublishers();
    }

    private function runConcurrentPublishers(bool $brokenLock = false): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        // Warm the clone so this exercises the lost-stage interleaving rather
        // than simply two competing git clone commands.
        CertificatePublisher::fromConfig()->refresh();
        $database = $this->remote->root.'/evidence.sqlite';
        $copy = new PDO('sqlite:'.$database);
        $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // The workers start only after the complete evidence copy. One
        // transaction avoids a durable disk flush for every seeded row.
        $copy->beginTransaction();
        foreach (DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
            $copy->exec($table->sql);
            foreach (DB::table($table->name)->get() as $row) {
                $data = (array) $row;
                $fields = implode(', ', array_map(fn (string $key): string => '"'.$key.'"', array_keys($data)));
                $statement = $copy->prepare('INSERT INTO "'.$table->name.'" ('.$fields.') VALUES ('.implode(',', array_fill(0, count($data), '?')).')');
                $statement->execute(array_values($data));
            }
        }
        $copy->commit();
        $copy = null;
        $workers = [];
        $nonce = bin2hex(random_bytes(16));
        $versions = ['2.11.0', '2.11.1'];
        foreach ($versions as $index => $version) {
            $fixture = $this->remote->root.'/worker-'.$version.'.json';
            file_put_contents($fixture, json_encode([
                'root' => $this->remote->root, 'pause' => $index === 0, 'version' => $version, 'commit' => self::COMMIT,
                'protocol_nonce' => $nonce, 'broken_clone_lock' => $brokenLock && $index === 1,
                'python_corrections' => app(PythonCoverageCorrections::class)->records(),
                'python_canonical_bindings' => app(PythonCoverageCorrections::class)->bindings(),
                'config' => [
                    'database.default' => 'sqlite', 'database.connections.sqlite.database' => $database,
                    'lab.certify.path' => $this->dir, 'lab.certify.remote' => $this->remote->bare,
                    'lab.certify.secret_key' => config('lab.certify.secret_key'),
                    'lab.certify.author_name' => 'flabs test', 'lab.certify.author_email' => 'flabs-test@example.test',
                ],
            ], JSON_THROW_ON_ERROR));
            // The watchdog bounds every phase; the old total process deadline
            // incorrectly charged B for A's intentional fixture hold and lock.
            $workers[] = new NativeProcess([PHP_BINARY, base_path('tests/Support/certify-worker.php'), $fixture], base_path(), timeout: null);
        }
        $this->lastWorkers = $workers;
        $watchdogs = [];
        $offsets = [0, 0];
        $completed = [false, false];
        $released = false;
        $clock = static fn (): float => hrtime(true) / 1e9;
        $drain = function (int $index) use (&$watchdogs, &$offsets, $versions): void {
            $file = $this->remote->root.'/protocol-'.$versions[$index].'.jsonl';
            if (! is_file($file)) {
                return;
            }
            $bytes = file_get_contents($file, offset: $offsets[$index], length: 1048577);
            if ($bytes === false || strlen($bytes) + $offsets[$index] > 1048576) {
                throw new RuntimeException('Worker protocol file exceeds its private fixture budget.');
            }
            $end = strrpos($bytes, "\n");
            if ($end === false) {
                if (strlen($bytes) > 8192) {
                    throw new RuntimeException('Worker protocol record exceeds its fixture budget.');
                }

                return;
            }
            foreach (explode("\n", substr($bytes, 0, $end)) as $line) {
                if (strlen($line) > 8192) {
                    throw new RuntimeException('Worker protocol record exceeds its fixture budget.');
                }
                $watchdogs[$index]->ingest(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            }
            $offsets[$index] += $end + 1;
        };
        try {
            $this->safeToDelete = false;
            $watchdogs[0] = new CertifyWorkerWatchdog($versions[0], $nonce, $clock, true);
            $workers[0]->start();
            while (in_array(false, $completed, true)) {
                foreach (array_keys($watchdogs) as $index) {
                    if (! $completed[$index]) {
                        $drain($index);
                    }
                }
                if ($watchdogs[0]->snapshot()['phase'] === 'paused' && ! isset($watchdogs[1])) {
                    $watchdogs[1] = new CertifyWorkerWatchdog($versions[1], $nonce, $clock, false);
                    $workers[1]->start();
                }
                if (isset($watchdogs[1]) && ! $released) {
                    $second = $watchdogs[1]->snapshot();
                    if ($second['acquired']) {
                        throw new RuntimeException('B acquired the clone before A was released; the controlled contention proof is broken.');
                    }
                    if ($second['contended']) {
                        $watchdogs[0]->releaseHold();
                        file_put_contents($this->remote->root.'/release', 'go');
                        $released = true;
                    }
                }
                foreach ($watchdogs as $index => $watchdog) {
                    if ($completed[$index]) {
                        continue;
                    }
                    $watchdog->assertWithinBudget();
                    if (! $workers[$index]->isRunning()) {
                        $drain($index);
                        $this->assertSame(0, $workers[$index]->getExitCode(), $workers[$index]->getOutput().$workers[$index]->getErrorOutput());
                        $watchdog->finish($workers[$index]->getExitCode() ?? -1);
                        $completed[$index] = true;
                    }
                }
                usleep(10000);
            }
            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->getExitCode(), $worker->getOutput().$worker->getErrorOutput());
                $this->assertStringContainsString('CERTIFIED', $worker->getOutput());
            }
            foreach (['2.11.0', '2.11.1'] as $version) {
                $certificate = $this->remote->published('holy-sheet', $version);
                $this->assertNotNull($certificate, "{$version} reported published but is absent remotely.");
                $this->assertTrue(CertificateSigner::verify($certificate, $this->publicKey));
                $this->assertSame($certificate, $this->certificate('holy-sheet', $version));
                $target = $this->remote->bareTarget();
                $proof = new NativeProcess($target->command(['cat-file', 'blob', 'main:holy-sheet/'.$version.'.json']), $target->root(), $target->environment(), timeout: 30);
                $proof->mustRun();
                $this->assertSame($proof->getOutput(), file_get_contents($this->dir.'/holy-sheet/'.$version.'.json'));
            }
        } catch (Throwable $exception) {
            $this->retainFixture = ! $brokenLock;
            $folder = storage_path('framework/testing/concurrency-failures');
            File::ensureDirectoryExists($folder);
            $evidence = ['nonce' => $nonce, 'root' => $this->remote->root, 'exception' => get_class($exception), 'message' => substr($exception->getMessage(), 0, 2000),
                'workers' => array_map(fn (CertifyWorkerWatchdog $watchdog): array => $watchdog->snapshot(), $watchdogs),
                'markers' => ['staged' => is_file($this->remote->root.'/staged'), 'released' => is_file($this->remote->root.'/release')]];
            $receipt = $folder.'/'.$nonce.'.json';
            file_put_contents($receipt, json_encode($evidence, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            if (! $brokenLock) {
                fwrite(STDERR, 'Concurrent worker phase receipt: '.$receipt.PHP_EOL);
            }
            throw $exception;
        } finally {
            $proof = CertifyWorkerCleanup::stop($this->remote->root, $workers);
            File::put($this->remote->root.'/cleanup.json', json_encode($proof, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $proofFolder = storage_path('framework/testing/concurrency-cleanup');
            File::ensureDirectoryExists($proofFolder);
            File::put($proofFolder.'/'.$nonce.'.json', json_encode($proof + [
                'root' => $this->remote->root,
                'workers' => array_map(fn (CertifyWorkerWatchdog $watchdog): array => $watchdog->snapshot(), $watchdogs),
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->safeToDelete = true;
        }
    }

    private function bareGit(array $arguments): void
    {
        $target = $this->remote->bareTarget();
        $process = new NativeProcess($target->command($arguments), $target->root(), $target->environment(), timeout: 15);
        $process->mustRun();
    }

    private function rewriteRemote(string $relative, callable $change): void
    {
        $work = $this->remote->root.'/peer-'.bin2hex(random_bytes(3));
        $this->remote->checkout($work);
        $target = new CertificateGit($work);
        $file = $work.'/'.$relative;
        File::ensureDirectoryExists(dirname($file));
        $existing = is_file($file) ? json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
        file_put_contents($file, json_encode($change($existing), JSON_THROW_ON_ERROR)."\n");
        foreach ([['add', '--', $relative], ['-c', 'user.name=peer', '-c', 'user.email=peer@example.test', 'commit', '-q', '-m', 'concurrent publication'], ['push', '-q', 'origin', 'HEAD:main']] as $arguments) {
            (new NativeProcess($target->command($arguments), $target->root(), $target->environment(), timeout: 15))->mustRun();
        }
    }

    private function interceptGit(callable $after): void
    {
        Process::fake(function (PendingProcess $pending) use ($after): ProcessResult {
            $real = new NativeProcess($pending->command, $pending->path, $pending->environment, timeout: 30);
            $real->run();
            $after($pending, $real);

            return new ProcessResult($real);
        });
    }

    public function test_a_published_version_is_not_replaced_by_another_commit_without_replace(): void
    {
        $test = $this->approvedWorkbook('Quarterly revenue');
        $this->settledRun($test, 'clean', self::COMMIT);
        $this->settledRun($test, 'clean', self::OTHER);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::OTHER])->assertSuccessful();

        // Same version, same commit again: fine, and pushes nothing new if identical.
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::OTHER])->assertSuccessful();

        // A different commit for the same version is refused...
        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('already holds holy-sheet/2.11.0.json for commit '.self::OTHER)
            ->assertFailed();
        $this->assertSame(self::OTHER, $this->remote->published('holy-sheet', '2.11.0')['commit']);

        $this->artisan('lab:certify', ['package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => self::COMMIT, '--replace' => true])->assertSuccessful();
        $this->assertSame(self::COMMIT, $this->remote->published('holy-sheet', '2.11.0')['commit']);
    }

    public function test_a_revision_keeps_its_benchmark_membership_and_a_deleted_test_leaves_it(): void
    {
        $tests = new LabTests;
        $draft = $tests->draft(new TestSpec(lab: 'documents', title: 'One', brief: 'b', structural: 's', semantic: 'm', kind: 'workbook'), 'operator');
        (new Benchmarks)->save('docs', 'Docs', [$draft['id']]);

        $revised = $tests->revise($draft['id'], new TestSpec(lab: 'documents', title: 'One, again', brief: 'b2', structural: 's', semantic: 'm', kind: 'workbook'));
        $this->assertSame([$revised['id']], (new Benchmarks)->find('docs')['tests']);

        $tests->delete($revised['id']);
        $this->assertSame([], (new Benchmarks)->find('docs')['tests']);
    }

    public function test_the_seeded_website_benchmark_bundles_every_approved_site_brief(): void
    {
        // Captured in setUp, before it cleared what the migrations seeded.
        ['benchmark' => $benchmark, 'sites' => $sites] = $this->seeded;

        $this->assertNotNull($benchmark);
        $this->assertNotSame([], $sites);
        $this->assertSame($sites, $benchmark['tests']);
        $this->assertSame([], $benchmark['packages'], 'Its coverage is derived from runs, never declared.');
    }

    // ------------------------------------------------------------------ helpers

    public function test_graph_certification_cannot_change_the_versions_used_as_explicit_aliases(): void
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Graph memory', brief: 'b', structural: 's', semantic: 'm', kind: 'agent-chat'), 'operator');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'agent-chat-v1']]);
        $tests->requestApproval($test['id']);
        $test = $tests->approveAsAgent($test['id'], 'fixture', 'Existing zero-paid scripted knowledge contract.');
        $stack = $this->used(['prism-graph', 'packagist', 'particle-academy/prism-graph', self::COMMIT]);
        $stack['used'][0]['version'] = '0.4.0';
        $run = $this->settledRun($test, 'clean', self::COMMIT, builder: 'reference', stack: $stack);
        DB::table('lab_runs')->where('id', $run)->update(['review_policy' => 'checks']);
        DB::table('lab_lanes')->where('run_id', $run)->update(['reference' => 'agent-chat-v1']);
        $this->artisan('lab:certify', ['package' => 'prism-graph', 'version' => '0.5.0', 'commit' => self::COMMIT, '--plan' => true])
            ->expectsOutputToContain('installed as 0.4.0')->assertFailed();
        $this->artisan('lab:certify', ['package' => 'prism-graph', 'version' => '0.4.0', 'commit' => self::COMMIT, '--plan' => true])->assertSuccessful();
        $this->assertSame([], glob($this->dir.'/prism-graph/*.json') ?: [], 'A plan never publishes.');
    }

    /** @return array<string,mixed> */
    private function approvedSite(string $title): array
    {
        $tests = new LabTests;
        // These fixtures measure npm UI packages. A PHP-only `page` cannot do
        // that; use the whole-kit browser contract without changing assertions.
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'site'), 'operator');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    /**
     * A stack whose `used` lists [repo, ecosystem, name, reference] entries.
     *
     * @param  array{0:string,1:string,2:string,3:?string}  ...$entries
     * @return array<string,mixed>
     */
    private function used(array ...$entries): array
    {
        return ['runtime' => 'php', 'used' => array_map(static fn (array $e): array => [
            'repo' => $e[0], 'ecosystem' => $e[1], 'name' => $e[2], 'version' => '1.0.0', 'reference' => $e[3],
        ], $entries)];
    }

    /**
     * @param  list<array<string,mixed>>|null  $lanes
     * @return array<string,mixed>
     */
    private function approvedWorkbook(string $title, ?array $lanes = null): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'documents', title: $title, brief: 'A workbook.', structural: 'One sheet.', semantic: 'Readable.', kind: 'workbook'), 'operator');
        (new TestLanes)->replace($test['id'], $lanes ?? [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    /**
     * A settled lane, as RunLaneJob leaves one: the run row, the lane row and
     * the observed stack.
     *
     * @param  array<string,mixed>  $test
     * @param  array<string,mixed>|null  $stack
     */
    private function settledRun(
        array $test,
        string $status,
        string $commit,
        bool $linked = true,
        string $runtime = 'php',
        string $writer = 'particle-academy/holy-sheet',
        string $builder = 'model',
        ?string $digest = null,
        ?array $stack = null,
    ): int {
        $defined = DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id');

        $runId = DB::table('lab_runs')->insertGetId([
            'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue',
            'digest' => $digest ?? $test['digest'], 'lane_order' => '[]', 'state' => 'done',
            'review_policy' => 'model', 'started_at' => now(), 'finished_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('lab_lanes')->insertGetId([
            'run_id' => $runId,
            'test_lane_id' => $linked ? $defined : null,
            'position' => 1,
            'runtime' => $runtime,
            'builder' => $builder,
            'model' => $builder === 'model' ? 'claude-haiku-5-5' : null,
            'reference' => $builder === 'model' ? null : 'premium',
            'status' => $status,
            'structural_outcome' => $status === 'clean' ? 'pass' : 'fail',
            'semantic_outcome' => $status === 'clean' ? 'pass' : 'fail',
            // `used` lives in its own column, as RunLaneJob writes it; a stack
            // without one is a lane recorded before the column existed.
            'used' => isset($stack['used']) ? json_encode($stack['used']) : null,
            'stack' => json_encode(array_diff_key($stack ?? [
                'runtime' => $runtime,
                'builder' => $builder,
                'writer' => ['name' => $writer, 'version' => '2.11.0', 'reference' => $commit],
            ], ['used' => true])),
            'finished_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $runId;
    }

    /** @return array<string,mixed> */
    private function certificate(string $package, string $version): array
    {
        $path = $this->dir.'/'.$package.'/'.$version.'.json';
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function sortedKeys(array $a): array
    {
        $keys = array_keys($a);
        sort($keys);

        return $keys;
    }
}
