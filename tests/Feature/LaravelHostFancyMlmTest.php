<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancyMlmChecks;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\LaravelHost\StepBook;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `fancy-mlm-host-v1`: particle-academy/fancy-mlm in a REAL Laravel host (the
 * starter kit, the candidate, and the half a consumer writes, the overlay
 * lanes/laravel-host/fancy-mlm/host: a commission ledger as its RewardSink, a
 * member per registered user, the referral link and post-sign-in onboarding
 * routes, the correction Gate).
 *
 * The runs under tests/Fixtures/laravel-host/fancy-mlm are REAL captures
 * (LaravelHostRunner::capture): `good` at the candidate (main, 0144871), and
 * one per deliberately broken host, each built from a copy of the candidate
 * with ONE patch (named in the fixture's `sabotage`). Each fails exactly its
 * step, the good one none. Every step also has a mutant that fails exactly it.
 */
final class LaravelHostFancyMlmTest extends TestCase
{
    private const LANE = 'fancy-mlm';

    private const REPO = 'fancy-mlm-php';

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = FancyMlmChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(FancyMlmChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(FancyMlmChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_good_run_is_a_real_capture_of_every_scenario_and_the_client_leg(): void
    {
        $run = $this->real('good');
        $this->assertSame('none', $run['sabotage']);
        $this->assertSame(self::REPO, $run['repo']);
        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(LaravelHostScenarios::inProcess(self::REPO), array_keys($run['inproc']['scenarios']));
        $this->assertSame('0.5.0', $run['inproc']['versions'][self::REPO]['changelog']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['base']);
        // The visitor really registered through Fortify, and the sign-in really migrated the session.
        $this->assertSame(201, $run['live']['register']['status']);
        $this->assertNotSame($run['live']['scan_first']['body']['session'], $run['live']['onboard']['body']['session']);
        // The host's ledger really received the engine's rewards.
        $this->assertCount(3, $run['inproc']['scenarios']['math-unilevel']['ledger']);
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // RequestSession::id() hashes the Laravel session id, which the sign-in migrates.
            'attribution keyed on the session id' => ['mlm-session-id', ['attribution']],
            // UpwardTree spends a level on an inactive upline it compresses past.
            'compression consumes a level' => ['mlm-level-on-inactive', ['commission-math']],
            // The Member model's updating guard no longer refuses a set sponsor.
            'the model guard is gone' => ['mlm-model-guard-dropped', ['sponsor-permanence']],
            // GateCorrectionAuthorizer no longer requires the ability to be defined.
            'an undefined ability defers to Gate::before' => ['mlm-gate-has-dropped', ['corrections']],
            // MlmManager stores the client's IP and user agent in the scan's context.
            'a scan stores the client' => ['mlm-records-client', ['privacy']],
            // ReferralProgram::pruneScans() no longer refuses a retention under the window.
            'pruning undercuts the window' => ['mlm-retention-unguarded', ['retention']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_step(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertSame($fixture, $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(FancyMlmChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the run recorded, and must fail exactly the
     * steps named. They pin the checks themselves, not the host.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        return [
            'a level-2 reward off by a cent' => [['commission-math'], static function (array &$r): void {
                $r['inproc']['scenarios']['math-unilevel']['rewards'][1]['amount'] = 74.99;
            }],
            'the tier multiplier ignored' => [['commission-math'], static function (array &$r): void {
                $r['inproc']['scenarios']['math-unilevel']['rewards'][1]['tier'] = 'default';
            }],
            'a fourth level paid' => [['commission-math'], static function (array &$r): void {
                $r['inproc']['scenarios']['math-unilevel']['rewards'][] = $r['inproc']['scenarios']['math-unilevel']['rewards'][2];
            }],
            'the ledger missed a row' => [['commission-math'], static function (array &$r): void {
                array_pop($r['inproc']['scenarios']['math-compression']['ledger']);
            }],
            'binary paid the enroller' => [['commission-math'], static function (array &$r): void {
                $r['inproc']['scenarios']['math-binary']['rewards'][0]['recipientMemberId'] = $r['inproc']['scenarios']['math-binary']['enroller'];
            }],
            'no compression still paid' => [['commission-math'], static function (array &$r): void {
                $r['inproc']['scenarios']['math-no-compression']['rewards'] = $r['inproc']['scenarios']['math-unilevel']['rewards'];
            }],
            'last touch won' => [['attribution'], static function (array &$r): void {
                $r['live']['onboard']['body']['decision']['sponsorMemberId'] = $r['live']['sponsors']['beta'];
            }],
            'a refresh counted twice' => [['attribution'], static function (array &$r): void {
                $r['live']['scan_repeat']['body']['status'] = 'recorded';
            }],
            'a stranger was attributed' => [['attribution'], static function (array &$r): void {
                $r['live']['unreferred_onboard']['body']['decision'] = ['attributed' => true, 'reason' => 'attributed'];
            }],
            'a revoked code attributed' => [['attribution'], static function (array &$r): void {
                $r['inproc']['scenarios']['attr-revoked']['decision']['reason'] = 'attributed';
            }],
            'the facade changed a sponsor' => [['sponsor-permanence'], static function (array &$r): void {
                $r['inproc']['scenarios']['perm-facade']['change'] = null;
            }],
            'the trigger let a raw update through' => [['sponsor-permanence'], static function (array &$r): void {
                $r['inproc']['scenarios']['perm-trigger']['clear'] = null;
            }],
            'a cycle closed' => [['sponsor-permanence'], static function (array &$r): void {
                $r['inproc']['scenarios']['perm-self-cycle']['cycle'] = null;
            }],
            'default deny bypassed' => [['corrections'], static function (array &$r): void {
                $r['inproc']['scenarios']['corr-default-deny']['threw'] = null;
            }],
            'a correction without an audit row' => [['corrections'], static function (array &$r): void {
                $r['inproc']['scenarios']['corr-admin']['audit'] = [];
            }],
            'the event fired before the commit' => [['corrections'], static function (array &$r): void {
                $r['inproc']['scenarios']['corr-rollback']['events'] = [['member' => '3', 'from' => '1', 'to' => '2']];
            }],
            'an audit row rewritten' => [['corrections'], static function (array &$r): void {
                $r['inproc']['scenarios']['corr-append-only']['update'] = null;
            }],
            'the user agent stored' => [['privacy'], static function (array &$r): void {
                $r['live']['db']['mlm_referral_scans'][0]['context'] = '{"agent":"LabPrivacyCanary/7.3 (fancy-mlm lane)"}';
            }],
            'an unkeyed session hash' => [['privacy'], static function (array &$r): void {
                $r['inproc']['scenarios']['privacy-hash-keyed']['stored'] = $r['inproc']['scenarios']['privacy-hash-keyed']['unkeyed'];
            }],
            'a short retention accepted' => [['retention'], static function (array &$r): void {
                $r['inproc']['scenarios']['retention-refuses']['exit'] = 0;
            }],
            'the attribution pruned with its scan' => [['retention'], static function (array &$r): void {
                $r['inproc']['scenarios']['retention-prunes']['attributions_after'] = 0;
            }],
            '/up is a 500' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['status'] = 500;
            }],
            'no version recorded' => [['versions'], static function (array &$r): void {
                $r['inproc']['versions']['fancy-mlm-php']['changelog'] = null;
            }],
            'a scenario never observed' => [['corrections'], static function (array &$r): void {
                unset($r['inproc']['scenarios']['corr-validation']);
            }],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_step(array $steps, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($steps, $this->failed(FancyMlmChecks::evaluate($run)));
    }

    public function test_every_step_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$steps]) {
            if (count($steps) === 1) {
                $alone[] = $steps[0];
            }
        }

        $this->assertSame(FancyMlmChecks::STEPS, array_values(array_intersect(FancyMlmChecks::STEPS, $alone)));
    }

    public function test_unknown_is_never_a_pass_and_never_a_fail(): void
    {
        // The served host is not reading the seeded database: every live step is unknown.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $out = FancyMlmChecks::evaluate($run);
        $this->assertSame(['attribution', 'privacy'], $this->failed($out));
        $this->assertTrue(StepBook::onlyUnknown($out['failures']));

        // The sign-in did not migrate the session: attribution across it was not exercised.
        $run = $this->real('good');
        $run['live']['onboard']['body']['session'] = $run['live']['scan_first']['body']['session'];
        $out = FancyMlmChecks::evaluate($run);
        $this->assertSame(['attribution'], $this->failed($out));
        $this->assertTrue($this->step($out, 'attribution')['unknown']);

        // ...but a real in-process failure in a live step is still a failure.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $run['inproc']['scenarios']['attr-self']['decision']['reason'] = 'attributed';
        $out = FancyMlmChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'attribution')['unknown']);
        $this->assertFalse(StepBook::onlyUnknown($out['failures']));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], FancyMlmChecks::evaluate($run)['failures']);

        $run = $this->real('good');
        $run['live']['errors'] = ['the client leg died'];
        $this->assertNotSame([], FancyMlmChecks::evaluate($run)['failures']);

        $out = FancyMlmChecks::evaluate([]);
        $this->assertSame(FancyMlmChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_the_brief_names_every_check_in_order_and_the_script_every_step(): void
    {
        $brief = LaravelHostBriefs::find('fancy-mlm-host-v1');
        $this->assertSame(self::REPO, $brief['repo']);
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(FancyMlmChecks::STEPS, $named[1]);

        $doc = LaravelHostScenarios::load(self::REPO);
        $this->assertSame(array_values(array_diff(FancyMlmChecks::STEPS, ['host-boots', 'versions'])), array_keys($doc['steps']));
        $ids = LaravelHostScenarios::inProcess(self::REPO);
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertFalse(LaravelHostScenarios::hasAux(self::REPO));
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/laravel-host/'.self::LANE."/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
