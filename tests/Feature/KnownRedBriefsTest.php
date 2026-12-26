<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\KnownRed;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\FindingsFixture;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * KNOWN-RED briefs (owner's ruling, 2026-11-11).
 *
 * A brief may be marked known-red only against a recorded finding whose cause is
 * a feature that does not exist yet. It never certifies anything, and it does
 * not block certifying another package while its latest run's failures are ONLY
 * that finding's checks. A brief that loaded the package being released must
 * pass outright, marked or not. The certificate lists every known-red brief.
 */
final class KnownRedBriefsTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private LabCertificateRemote $remote;

    protected function setUp(): void
    {
        parent::setUp();
        FindingsFixture::install();

        // Only the suite each case builds.
        foreach (['lab_known_red_events', 'lab_known_red', 'lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_benchmark_tests', 'lab_benchmarks', 'lab_tests'] as $table) {
            DB::table($table)->delete();
        }

        $pair = sodium_crypto_sign_keypair();
        $this->remote = new LabCertificateRemote(storage_path('framework/testing/lab-certificates-'.bin2hex(random_bytes(4))));
        config(['lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair))]);
    }

    protected function tearDown(): void
    {
        $this->remote->remove();
        parent::tearDown();
    }

    public function test_a_known_red_brief_whose_failures_are_only_its_findings_checks_does_not_block(): void
    {
        [$exercises, $knownRed] = $this->benchmark();
        // fancy-x-files is not S11's package, so S11 does not block it.
        $this->settle($exercises, 'clean', [], $this->usesXFiles());
        $this->settle($knownRed, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
        ]);
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens cannot wrap until fancy-cms has overflowWrap.');

        $this->artisan('lab:certify', ['package' => 'fancy-x-files', 'version' => '0.3.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('CERTIFIED fancy-x-files 0.3.0')
            ->assertSuccessful();
    }

    public function test_an_extra_failing_check_in_a_known_red_brief_blocks(): void
    {
        [$exercises, $knownRed] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesFancyCms());
        $this->settle($knownRed, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
            ['check' => 'acceptance', 'page' => null, 'width' => null, 'detail' => 'form:/contact:contact: empty submit NOT refused'],
        ]);
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        $result = (new LabCertification)->evaluate('fancy-cms', '0.9.0', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString('known-red against S11, but run', implode("\n", $result['refusals']));
        $this->assertStringContainsString('[acceptance] form:/contact:contact', implode("\n", $result['refusals']));
        $this->assertStringNotContainsString('[render.overflow]', implode("\n", $result['refusals']), 'the finding\'s own check is explained');

        $this->artisan('lab:certify', ['package' => 'fancy-cms', 'version' => '0.9.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('known-red against S11, but run')
            ->assertFailed();
    }

    public function test_a_known_red_brief_does_not_block_the_other_packages_it_loaded(): void
    {
        // hostile-facts, known-red against S11 (fancy-cms), loads every package
        // a kit page loads. Its only failures are S11's.
        [$exercises, $knownRed] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesKit());
        $this->settle($knownRed, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
        ], $this->usesKit());
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        foreach (['react-fancy', 'fancy-echarts', 'fancy-inertia'] as $package) {
            $result = (new LabCertification)->evaluate($package, '1.0.0', self::COMMIT);
            $this->assertSame([], $result['refusals'], "{$package} is not blocked by a brief known-red against another package's finding");
            $this->assertSame('S11', $result['certificate']['known_red'][0]['finding']);
            $this->assertNotContains($knownRed['key'], array_column($result['certificate']['tests'], 'id'), 'and it certifies nothing');
        }
    }

    public function test_a_known_red_brief_blocks_its_findings_own_package(): void
    {
        [$exercises, $knownRed] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesKit());
        $this->settle($knownRed, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
        ], $this->usesKit());
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        $result = (new LabCertification)->evaluate('fancy-cms', '0.9.0', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString("S11 is fancy-cms's own finding", implode("\n", $result['refusals']));
    }

    public function test_an_extra_non_finding_failure_blocks_every_package_the_brief_loaded(): void
    {
        [$exercises, $knownRed] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesKit());
        $this->settle($knownRed, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
            ['check' => 'contrast', 'page' => '/', 'width' => 1280, 'detail' => '1 node(s) below the contrast minimum'],
        ], $this->usesKit());
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        foreach (['react-fancy', 'fancy-echarts', 'fancy-inertia', 'fancy-cms'] as $package) {
            $refusals = implode("\n", (new LabCertification)->evaluate($package, '1.0.0', self::COMMIT)['refusals']);
            $this->assertStringContainsString('[contrast]', $refusals, "{$package} is blocked by a failure S11 does not explain");
        }
    }

    public function test_a_brief_not_marked_known_red_that_loaded_the_package_must_pass_outright(): void
    {
        [$exercises, $other] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesKit());
        $this->settle($other, 'failed', [
            ['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'scrolls horizontally: 380 px wide'],
        ], $this->usesKit());

        $this->assertNull((new LabCertification)->evaluate('react-fancy', '1.0.0', self::COMMIT)['certificate']);
    }

    public function test_an_unknown_finding_id_is_refused(): void
    {
        [, $knownRed] = $this->benchmark();

        $this->artisan('lab:known-red', ['test' => $knownRed['key'], 'finding' => 'S99', '--reason' => 'x'])
            ->expectsOutputToContain('No recorded finding S99')
            ->assertFailed();

        $this->assertNull((new KnownRed)->find($knownRed['id']));
    }

    public function test_a_finding_that_is_a_defect_or_a_blocker_cannot_excuse_a_brief(): void
    {
        [, $knownRed] = $this->benchmark();

        foreach (['K1' => 'defect', 'K16' => 'blocked'] as $id => $cause) {
            try {
                (new KnownRed)->mark($knownRed['id'], $id, 'x');
                $this->fail("{$id} ({$cause}) was accepted");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('only a feature that does not exist yet', $e->getMessage());
            }
        }
        $this->assertNull((new KnownRed)->find($knownRed['id']));
    }

    public function test_the_certificate_lists_every_known_red_brief_with_its_finding(): void
    {
        [$exercises, $knownRed] = $this->benchmark();
        $this->settle($exercises, 'clean', [], $this->usesXFiles());
        $run = $this->settle($knownRed, 'failed', [['check' => 'render.overflow', 'page' => '/', 'width' => 375, 'detail' => 'x']]);
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        $this->artisan('lab:certify', ['package' => 'fancy-x-files', 'version' => '0.3.0', 'commit' => self::COMMIT])->assertSuccessful();

        $certificate = $this->remote->published('fancy-x-files', '0.3.0');
        // Canonical JSON sorts keys, so compare as a map.
        $this->assertEquals([['test' => $knownRed['key'], 'finding' => 'S11', 'run_id' => $run, 'result' => 'failed']], $certificate['known_red']);
        // A known-red brief never certifies anything: it is not among the passes.
        $this->assertNotContains($knownRed['key'], array_column($certificate['tests'], 'id'));
    }

    public function test_a_package_covered_only_by_known_red_briefs_is_refused(): void
    {
        [, $knownRed] = $this->benchmark();
        DB::table('lab_benchmark_tests')->where('test_id', '!=', $knownRed['id'])->delete();
        $this->settle($knownRed, 'clean', [], $this->usesFancyCms());
        (new KnownRed)->mark($knownRed['id'], 'S11', 'Long tokens.');

        $this->artisan('lab:certify', ['package' => 'fancy-cms', 'version' => '0.9.0', 'commit' => self::COMMIT])
            ->expectsOutputToContain('a known-red brief never certifies')
            ->assertFailed();
    }

    public function test_marking_and_unmarking_are_audited_with_the_lab_acting_as_the_owner(): void
    {
        [, $knownRed] = $this->benchmark();

        $this->artisan('lab:known-red', ['test' => $knownRed['key'], 'finding' => 'S11', '--reason' => 'Long tokens.'])->assertSuccessful();
        $this->artisan('lab:known-red', ['test' => $knownRed['key'], '--unmark' => true, '--reason' => 'fancy-cms shipped overflowWrap.'])->assertSuccessful();

        $events = DB::table('lab_known_red_events')->orderBy('id')->get();
        $this->assertSame(['mark', 'unmark'], $events->pluck('action')->all());
        $this->assertSame(['S11', 'S11'], $events->pluck('finding_id')->all());
        $this->assertSame([KnownRed::actor(), KnownRed::actor()], $events->pluck('actor')->all());
        $this->assertStringContainsString('owner', KnownRed::actor());
        $this->assertSame(['Long tokens.', 'fancy-cms shipped overflowWrap.'], $events->pluck('reason')->all());
        $this->assertNull((new KnownRed)->find($knownRed['id']));
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0: array<string,mixed>, 1: array<string,mixed>} two approved site tests in one benchmark */
    private function benchmark(): array
    {
        $a = $this->approvedSite('Exercises the package');
        $b = $this->approvedSite('Known red');
        (new Benchmarks)->save('kit', 'Kit', [$a['id'], $b['id']]);

        return [$a, $b];
    }

    /** @return array<string,mixed> */
    private function approvedSite(string $title): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'site'), 'operator');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'kit-v1']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    /** @return list<array<string,mixed>> */
    private function usesFancyCms(): array
    {
        return [['repo' => 'fancy-cms', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cms', 'version' => '0.9.0', 'reference' => self::COMMIT]];
    }

    /** @return list<array<string,mixed>> */
    private function usesXFiles(): array
    {
        return [['repo' => 'fancy-x-files', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-x-files', 'version' => '0.3.0', 'reference' => self::COMMIT]];
    }

    /** @return list<array<string,mixed>> what every kit page loads, each at the candidate commit */
    private function usesKit(): array
    {
        $out = $this->usesFancyCms();
        foreach (['react-fancy', 'fancy-echarts', 'fancy-inertia'] as $repo) {
            $out[] = ['repo' => $repo, 'ecosystem' => 'npm', 'name' => '@particle-academy/'.$repo, 'version' => '1.0.0', 'reference' => self::COMMIT];
        }

        return $out;
    }

    /**
     * A settled kit site lane: its report carries the failures, `used` what loaded.
     *
     * @param  list<array<string,mixed>>  $failures
     * @param  list<array<string,mixed>>  $used
     */
    private function settle(array $test, string $status, array $failures, array $used = []): int
    {
        $runId = DB::table('lab_runs')->insertGetId([
            'test_id' => $test['id'], 'lab' => 'sites', 'mode' => 'queue', 'digest' => $test['digest'], 'lane_order' => '[]',
            'state' => 'done', 'review_policy' => 'checks', 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lab_lanes')->insert([
            'run_id' => $runId, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'),
            'position' => 1, 'runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'kit-v1',
            'status' => $status, 'structural_outcome' => $status === 'clean' ? 'pass' : 'fail', 'semantic_outcome' => 'unknown',
            'report' => json_encode(['kind' => 'kit-site', 'failures' => $failures]),
            'used' => json_encode($used), 'stack' => json_encode(['instrument' => 'kit-site', 'builder' => 'reference', 'runtime' => 'php']),
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $runId;
    }
}
