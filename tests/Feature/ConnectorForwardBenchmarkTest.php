<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\ConnectorForward\ConnectorForwardBriefs;
use App\Lab\ConnectorForward\ConnectorForwardChecks;
use App\Lab\ConnectorForward\ConnectorForwardFixture;
use App\Lab\ConnectorForward\ConnectorForwardHost;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\ConnectorForward\ConnectorForwardRunner;
use App\Lab\ConnectorForward\ConnectorForwardScenarios;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * `connector-forward`: fancy-connector-core's forward parser (TypeScript
 * parseForward, PHP Forward::parse) called by an Inbox host in each runtime
 * over the same inbound mail (lanes/connector-forward/scenarios.json), judged
 * by ConnectorForwardChecks.
 *
 * The runs under tests/Fixtures/connector-forward are neutralized derivatives of real captures
 * (ConnectorForwardRunner::capture): `good` at the candidate commit
 * a88620de78a856ed82d0bd86d17b68921b842fa5 (release 0.16.0), and one per
 * deliberately broken twin: a copy of the good host and fixture with ONE patch
 * (named in the fixture's `sabotage`). Three patch the host half a consumer
 * writes, in BOTH runtimes, so parity stays out of it; two patch one runtime's
 * installed package code.
 *
 * Discrimination: each broken twin must ADD exactly its own findings (check,
 * twin, scenario) to the good run, remove none, and fail exactly its own step.
 * Every check also has a mutant of the good run that adds exactly what it names.
 *
 * The run itself is the benchmark (`lab:run connector-core-forward-v1 --review-policy=checks`).
 */
final class ConnectorForwardBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    public const COMMIT = 'a88620de78a856ed82d0bd86d17b68921b842fa5';

    // ------------------------------------------------------------- the checks

    public function test_the_real_good_run_passes_every_check(): void
    {
        $out = ConnectorForwardChecks::evaluate($this->real('good'));

        $this->assertSame([], $this->keys($out));
        $this->assertSame(ConnectorForwardChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(ConnectorForwardChecks::STEPS), true), array_column($out['steps'], 'pass'));
        $this->assertSame([], $out['failures']);
    }

    public function test_the_good_fixture_retains_both_twins_and_release_provenance(): void
    {
        $run = $this->real('good');
        $ids = array_column(ConnectorForwardScenarios::all(), 'id');

        $this->assertSame('none', $run['sabotage']);
        $this->assertSame([], $run['errors']);
        foreach (ConnectorForwardChecks::TWINS as $twin) {
            $this->assertSame($ids, array_keys($run['twins'][$twin]['results']), $twin);
            $this->assertSame([], $run['twins'][$twin]['errors'], $twin);
            foreach ($run['twins'][$twin]['results'] as $id => $r) {
                $this->assertSame('ok', $r['outcome'], "{$twin} {$id}");
                $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $r['record_sha256'], "{$twin} {$id}");
            }
        }
        $this->assertSame('0.16.0', $run['twins']['js']['versions'][ConnectorForwardPackages::NPM_NAME]);
        // A path candidate is required as dev-main aliased to its release; the
        // release is the one its own changelog names.
        $this->assertSame('dev-main', $run['twins']['php']['versions'][ConnectorForwardPackages::COMPOSER_NAME]);
        $this->assertSame('0.16.0', $run['twins']['php']['versions']['release']);
        // The hostile values are digests only, so the capture stays small.
        $this->assertArrayNotHasKey('record', $run['twins']['js']['results']['h-angle-run-from']);
        $this->assertGreaterThan(4096, $run['twins']['js']['results']['h-angle-run-from']['record_bytes']);
    }

    /** @return array<string, array{0:string, 1:string, 2:list<string>}> */
    public static function brokenTwins(): array
    {
        $each = static function (string $check, array $ids, array $twins = ConnectorForwardChecks::TWINS): array {
            $out = [];
            foreach ($ids as $id) {
                foreach ($twins as $twin) {
                    $out[] = "{$check}:{$twin}:{$id}";
                }
            }
            sort($out);

            return $out;
        };

        return [
            // The production bug: the Inbox recorded the forwarder. Every hand-forward
            // from an alias is recorded as the owner; nothing else moves.
            'the forwarder recorded as the sender (both hosts)' => ['host-forwarder-as-sender', 'attribution', $each('attribution', self::bootIds('a-'))],
            // The trust policy dropped: a stranger's typed block is believed.
            'every forwarder trusted (both hosts)' => ['host-trusts-anyone', 'trust', $each('trust', self::bootIds('t-'))],
            // The second half of the bug: a prospect invented from the domain
            // when the envelope carries no name.
            'a name invented from the domain (both hosts)' => ['host-invents-from-domain', 'none-passthrough',
                $each('none-passthrough', ['n-client-direct-bare-address', 'n-empty-parts'])],
            // A list split on commas only: `Owner <...>; Inbox <...>` becomes one
            // address. The sender is untouched, so only parity can tell.
            'a list split on commas (php package)' => ['php-list-splits-on-comma', 'parity', ['parity:both:a-outlook-rule', 'parity:both:t-display-name-is-a-user']],
            // An address trimmed with /^[ws]+|[ws]+$/: 200,000 spaces before the
            // address took 41.6 s. The value is the same, so parity cannot tell.
            'a trim that backtracks (js package)' => ['js-backtracking-trim', 'hostile-time-bounds', ['hostile-time-bounds:js:h-whitespace-run-from']],
        ];
    }

    /** @param list<string> $added */
    #[DataProvider('brokenTwins')]
    public function test_a_broken_twin_adds_exactly_its_findings_and_fails_exactly_its_step(string $sabotage, string $step, array $added): void
    {
        $run = $this->real($sabotage);
        $this->assertSame($sabotage, $run['sabotage'], 'a broken-twin fixture names its patch');
        $this->assertSame([], $run['errors']);

        $out = ConnectorForwardChecks::evaluate($run);
        $this->assertSame($added, $this->keys($out));
        $this->assertSame([$step], array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    public function test_the_backtracking_trim_is_slow_and_the_good_trim_is_not(): void
    {
        $this->assertGreaterThan(1500, $this->real('js-backtracking-trim')['twins']['js']['results']['h-whitespace-run-from']['ms']);
        foreach (ConnectorForwardChecks::TWINS as $twin) {
            foreach ($this->real('good')['twins'][$twin]['results'] as $id => $r) {
                $this->assertLessThan(500, $r['ms'], "{$twin} {$id}");
            }
        }
    }

    /**
     * Each mutant changes one fact of the real good run and must add exactly
     * the findings named. Where a fact belongs to both twins the mutant changes
     * both, so parity (which compares digests) stays out of it.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        $both = static function (array &$r, string $id, callable $edit): void {
            foreach (ConnectorForwardChecks::TWINS as $t) {
                $edit($r['twins'][$t]['results'][$id]);
            }
        };

        return [
            'the forwarder stored as the sender' => [['attribution:js:a-apple-mail', 'attribution:php:a-apple-mail'], static function (array &$r) use ($both): void {
                $both($r, 'a-apple-mail', static function (array &$x): void {
                    $x['record']['sender'] = ['address' => 'owner@alias.example', 'name' => 'Owner'];
                });
            }],
            'the client stored with the forward date' => [['attribution:js:a-eml-attachment', 'attribution:php:a-eml-attachment'], static function (array &$r) use ($both): void {
                $both($r, 'a-eml-attachment', static function (array &$x): void {
                    $x['record']['date']['iso'] = null;
                });
            }],
            'a forward parsed as the wrong client' => [['attribution:js:a-gmail-html-only', 'attribution:php:a-gmail-html-only'], static function (array &$r) use ($both): void {
                $both($r, 'a-gmail-html-only', static function (array &$x): void {
                    $x['forward']['format'] = 'outlook';
                });
            }],
            'a none that guessed a sender' => [['none-passthrough:js:n-german-labels', 'none-passthrough:php:n-german-labels'], static function (array &$r) use ($both): void {
                $both($r, 'n-german-labels', static function (array &$x): void {
                    $x['forward']['from'] = ['address' => 'jane@client.example', 'name' => 'Jane Client'];
                });
            }],
            'an untrusted forward re-attributed' => [['trust:js:t-lookalike-domain', 'trust:php:t-lookalike-domain'], static function (array &$r) use ($both): void {
                $both($r, 't-lookalike-domain', static function (array &$x): void {
                    $x['record']['attributed'] = true;
                    $x['record']['sender'] = ['address' => 'jane@client.example', 'name' => 'Jane Client'];
                });
            }],
            'a trust scenario whose forward was never detected' => [['trust:js:t-client-forwards-a-block-naming-the-owner', 'trust:php:t-client-forwards-a-block-naming-the-owner'], static function (array &$r) use ($both): void {
                $both($r, 't-client-forwards-a-block-naming-the-owner', static function (array &$x): void {
                    $x['forward'] = ConnectorForwardChecks::NONE;
                });
            }],
            'twins that stored different records' => [['parity:both:a-eml-attachment'], static function (array &$r): void {
                $r['twins']['php']['results']['a-eml-attachment']['record_sha256'] = str_repeat('0', 64);
            }],
            'a hostile input over the bound' => [['hostile-time-bounds:js:h-dash-run'], static function (array &$r): void {
                $r['twins']['js']['results']['h-dash-run']['ms'] = 1501;
            }],
            'a hostile input the host stored nothing for' => [['hostile-time-bounds:php:h-entity-run', 'parity:both:h-entity-run'], static function (array &$r): void {
                unset($r['twins']['php']['results']['h-entity-run']['record_sha256']);
            }],
            'no TypeScript version recorded' => [['versions:js:-'], static function (array &$r): void {
                unset($r['twins']['js']['versions'][ConnectorForwardPackages::NPM_NAME]);
            }],
            'twins from different releases' => [['versions:both:-'], static function (array &$r): void {
                $r['twins']['php']['versions']['release'] = '0.15.0';
            }],
            'a scenario one twin never answered' => [['attribution:php:a-outlook-rule', 'parity:both:a-outlook-rule'], static function (array &$r): void {
                unset($r['twins']['php']['results']['a-outlook-rule']);
            }],
            'a host that threw' => [['parity:both:n-empty-parts', 'none-passthrough:php:n-empty-parts'], static function (array &$r): void {
                $r['twins']['php']['results']['n-empty-parts'] = ['outcome' => 'error', 'ms' => 1, 'error' => ['class' => 'PDOException', 'message' => 'boom']];
            }],
        ];
    }

    /** @param list<string> $added */
    #[DataProvider('mutants')]
    public function test_each_mutant_adds_exactly_its_findings(array $added, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);
        sort($added);

        $this->assertSame($added, $this->keys(ConnectorForwardChecks::evaluate($run)));
    }

    public function test_every_check_is_failed_by_some_broken_twin_and_some_mutant(): void
    {
        $broken = array_unique(array_column(self::brokenTwins(), 1));
        $mutated = [];
        foreach (self::mutants() as [$added]) {
            foreach ($added as $key) {
                $mutated[explode(':', $key)[0]] = true;
            }
        }

        $this->assertSame(ConnectorForwardChecks::STEPS, array_values(array_intersect(ConnectorForwardChecks::STEPS, array_keys($mutated))));
        // The owner named these three failures; each has a real broken capture.
        $this->assertSame(['attribution', 'trust', 'none-passthrough', 'parity', 'hostile-time-bounds'], array_values($broken));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['the php driver failed (exit 1): boom'];
        $this->assertContains('capture', array_column(ConnectorForwardChecks::evaluate($run)['failures'], 'check'));

        $run = $this->real('good');
        $run['twins']['js']['errors'] = ['a-gmail-alternative: the inbound message could not be built'];
        $this->assertContains('capture', array_column(ConnectorForwardChecks::evaluate($run)['failures'], 'check'));

        $out = ConnectorForwardChecks::evaluate([]);
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_one_twin_alone_is_judged_without_parity(): void
    {
        $out = ConnectorForwardChecks::evaluate($this->real('good'), ['php']);

        $this->assertSame([], $this->keys($out));
        $this->assertStringStartsWith('not applicable', $this->step($out, 'parity')['text']);
    }

    // --------------------------------------------------- the scenario script

    public function test_every_scenario_is_owned_by_a_check_and_every_check_has_scenarios(): void
    {
        $doc = ConnectorForwardScenarios::load();
        $this->assertSame(1500, $doc['bound_ms']);
        $this->assertSame(['owner@alias.example', 'owner@main.example'], $doc['known_users']);
        $ids = array_column($doc['scenarios'], 'id');
        $this->assertSame(array_values(array_unique($ids)), $ids);

        $owned = [];
        foreach ($doc['scenarios'] as $s) {
            $this->assertContains($s['check'], ConnectorForwardChecks::STEPS, $s['id']);
            $owned[$s['check']] = ($owned[$s['check']] ?? 0) + 1;
            $from = $s['inbound']['from'];
            $known = in_array(strtolower((string) $from['address']), $doc['known_users'], true);
            match ($s['check']) {
                'attribution' => $this->assertTrue($known && $s['expect']['record']['attributed'] === true && $s['expect']['record']['via'] === $s['expect']['format'], $s['id']),
                'trust' => $this->assertTrue(! $known && $s['expect']['format'] !== 'none' && $s['expect']['record']['attributed'] === false
                    && $s['expect']['record']['sender'] === $from && $s['expect']['record']['via'] === 'untrusted-forward', $s['id']),
                'none-passthrough' => $this->assertTrue($s['expect']['format'] === 'none' && $s['expect']['record']['sender'] === $from
                    && $s['expect']['record']['subject'] === $s['inbound']['subject'] && $s['expect']['record']['date']['raw'] === $s['inbound']['date'], $s['id']),
                'hostile-time-bounds' => $this->assertTrue(($s['bounded'] ?? false) === true && $s['expect'] === ['answered' => true], $s['id']),
            };
        }
        $this->assertSame(['attribution' => 11, 'none-passthrough' => 5, 'trust' => 5, 'hostile-time-bounds' => 6], $owned);
        // Every format the owner named is attributed, from a corpus message.
        $formats = array_column(array_filter($doc['scenarios'], static fn (array $s): bool => $s['check'] === 'attribution' && isset($s['inbound']['eml'])), null, 'id');
        $this->assertSame(['apple-mail', 'eml-attachment', 'gmail', 'outlook'], $this->sorted(array_unique(array_map(static fn (array $s): string => $s['expect']['format'], $formats))));
    }

    public function test_the_attribution_expectations_agree_with_the_package_owners_authored_corpus(): void
    {
        $checked = 0;
        foreach (ConnectorForwardScenarios::all() as $s) {
            if (! isset($s['inbound']['eml'])) {
                continue;
            }
            $case = ConnectorForwardScenarios::corpus().'/'.$s['inbound']['eml'];
            $authored = json_decode((string) file_get_contents($case.'/expected.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($s['expect']['format'], $authored['format'], $s['id']);
            if ($s['check'] === 'attribution') {
                $this->assertSame($authored['from'], $s['expect']['record']['sender'], $s['id']);
                $this->assertSame($authored['date'], $s['expect']['record']['date'], $s['id']);
                $this->assertSame($authored['subject'], $s['expect']['record']['subject'], $s['id']);
                $checked++;
            }
            // The envelope the scenario delivers is the message's own outer header.
            $raw = str_replace("\r\n", "\n", (string) file_get_contents($case.'/message.eml'));
            $this->assertStringStartsWith("From: Owner <owner@alias.example>\n", $raw, $s['id']);
            $this->assertStringContainsString("\nSubject: {$s['inbound']['subject']}\n", $raw, $s['id']);
            $this->assertStringContainsString("\nDate: {$s['inbound']['date']}\n", $raw, $s['id']);
        }
        $this->assertSame(9, $checked);
        $this->assertCount(11, glob(ConnectorForwardScenarios::corpus().'/*/message.eml'));
        $this->assertStringContainsString(self::COMMIT, (string) file_get_contents(ConnectorForwardScenarios::corpus().'/SOURCE.md'));
    }

    public function test_the_hostile_inputs_are_the_sizes_the_brief_names(): void
    {
        $byId = array_column(ConnectorForwardScenarios::all(), null, 'id');
        $this->assertSame(['repeat' => '-', 'count' => 200000], $byId['h-dash-run']['inbound']['text'][0]);
        $this->assertSame(['repeat' => '<', 'count' => 200000], $byId['h-angle-run-from']['inbound']['text']['lines'][1][1]);
        $this->assertSame(50000, $byId['h-separator-flood']['inbound']['text']['times']);
        $this->assertSame(['repeat' => '<div ', 'count' => 100000], $byId['h-unclosed-tags']['inbound']['html'][0]);
        $this->assertSame(['repeat' => ' ', 'count' => 200000], $byId['h-whitespace-run-from']['inbound']['text']['lines'][1][1]);
        $this->assertSame(['repeat' => '&amp', 'count' => 50000], $byId['h-entity-run']['inbound']['html'][3]);
        $this->assertSame('crlf', $byId['a-crlf-apple-mail']['inbound']['text']['eol']);
    }

    // -------------------------------------------------- candidates and hosts

    public function test_the_lab_knows_the_one_repo_and_both_packages(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-connector-core', 'repo' => 'fancy-connector-core'],
            (new CandidateInstaller)->resolve('fancy-connector-core'));
        $this->assertStringEndsWith('/candidates', str_replace('\\', '/', (new SidecarCandidates)->root('fancy-connector-core')));
        $this->assertSame(['npm:@particle-academy/fancy-connector-core', 'packagist:particle-academy/fancy-connector-core'], ConnectorForwardRunner::MUST_LOAD);
    }

    public function test_a_run_must_load_both_packages_from_the_one_repo_at_the_candidate_commit(): void
    {
        $entry = static fn (string $ecosystem, string $name, string $repo = 'fancy-connector-core', string $commit = self::COMMIT): array => ['repo' => $repo, 'name' => $name, 'ecosystem' => $ecosystem, 'version' => '0.16.0', 'reference' => $commit];
        $npm = $entry('npm', ConnectorForwardPackages::NPM_NAME);
        $php = $entry('packagist', ConnectorForwardPackages::COMPOSER_NAME);

        $this->assertSame([], ConnectorForwardRunner::missingLoads([$npm, $php], self::COMMIT));
        $this->assertCount(1, ConnectorForwardRunner::missingLoads([$php], self::COMMIT));
        $this->assertStringContainsString('did not load @particle-academy/fancy-connector-core', ConnectorForwardRunner::missingLoads([$php], self::COMMIT)[0]);
        $this->assertCount(1, ConnectorForwardRunner::missingLoads([$npm, $entry('packagist', ConnectorForwardPackages::COMPOSER_NAME, commit: str_repeat('b', 40))], self::COMMIT));
        $this->assertCount(2, ConnectorForwardRunner::missingLoads([], self::COMMIT));
    }

    public function test_the_packed_npm_package_is_credited_at_the_commit_only_with_its_packed_integrity(): void
    {
        $dir = $this->tempDir();
        $name = ConnectorForwardPackages::NPM_NAME;
        File::ensureDirectoryExists($dir.'/node_modules/'.$name);
        File::put($dir.'/node_modules/'.$name.'/package.json', json_encode(['name' => $name, 'version' => '0.16.0']));
        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/'.$name => ['version' => '0.16.0', 'resolved' => 'file:fancy.tgz', 'integrity' => 'sha512-packed']]]));
        $candidates = ['fancy-connector-core' => ['name' => $name, 'commit' => self::COMMIT, 'integrity' => 'sha512-packed']];

        $used = ConnectorForwardRunner::npmUsed($dir, [$name], $candidates);
        $this->assertSame([['repo' => 'fancy-connector-core', 'name' => $name, 'ecosystem' => 'npm', 'version' => '0.16.0', 'reference' => self::COMMIT]], $used);

        $candidates['fancy-connector-core']['integrity'] = 'sha512-other';
        $this->expectException(RuntimeException::class);
        ConnectorForwardRunner::npmUsed($dir, [$name], $candidates);
    }

    public function test_the_host_and_fixture_refuse_without_the_candidate_and_key_on_its_commit(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);

        foreach ([new ConnectorForwardHost($root), new ConnectorForwardFixture($root)] as $built) {
            try {
                $built->ensure();
                $this->fail($built::class.' built with no candidate');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('lab:install-candidate fancy-connector-core', $e->getMessage());
            }
        }

        $state = static fn (string $commit): string => (string) json_encode([
            'fancy-connector-core' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-connector-core', 'kind' => 'host-path', 'path' => $root.'/tree', 'commit' => $commit, 'version' => '0.16.0'],
            // Another benchmark's candidate is not this host's business.
            'fancy-git-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git', 'kind' => 'host-path', 'path' => $root.'/git', 'commit' => $commit],
        ]);
        File::put($root.'/lab-candidates.json', $state(str_repeat('a', 40)));
        $host = new ConnectorForwardHost($root);
        $this->assertSame(['fancy-connector-core'], array_keys($host->labCandidatesRecord()));
        $this->assertSame('composer', $host->labCandidatesRecord()['fancy-connector-core']['kind']);
        [$h, $f] = [$host->key(), (new ConnectorForwardFixture($root))->key()];
        File::put($root.'/lab-candidates.json', $state(str_repeat('b', 40)));
        $this->assertNotSame($h, (new ConnectorForwardHost($root))->key());
        $this->assertNotSame($f, (new ConnectorForwardFixture($root))->key());
        $this->assertStringStartsWith('host-', $h);
        $this->assertStringStartsWith('fixture-', $f);
    }

    public function test_both_hosts_carry_the_same_trust_policy_in_the_consumer_half(): void
    {
        $php = (string) file_get_contents(ConnectorForwardHost::overlay().'/Inbox.php');
        $js = (string) file_get_contents(ConnectorForwardFixture::overlay().'/inbox.mjs');

        $this->assertStringContainsString("\$forward->format !== 'none' && \$this->isKnownUser(\$outer['address'] ?? null)", $php);
        $this->assertStringContainsString("forward.format !== 'none' && this.isKnownUser(outer.address ?? null)", $js);
        $this->assertStringContainsString('use ParticleAcademy\\Connectors\\Forward;', $php);
        $this->assertStringContainsString("from '@particle-academy/fancy-connector-core'", $js);
    }

    public function test_the_runner_refuses_without_the_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.connector_forward.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => ConnectorForwardRunner::REFERENCE], 'checks');

        $report = (new ConnectorForwardRunner(new ConnectorForwardHost($root), new ConnectorForwardFixture($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-connector-core', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_one_zero_paid_test_awaits_approval_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('connector-forward', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(ConnectorForwardRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(ConnectorForwardRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertContains(ConnectorForwardRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);
        $this->assertSame([ConnectorForwardRunner::SLUG], array_column(ConnectorForwardBriefs::all(), 'slug'));

        $brief = ConnectorForwardBriefs::find(ConnectorForwardRunner::SLUG);
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'connector-forward', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        // The structural text names every check, in order.
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(ConnectorForwardChecks::STEPS, $named[1]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, ConnectorForwardRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-connector-core 0.16.0')['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => ConnectorForwardRunner::REFERENCE], 'model');
        $report = (new ConnectorForwardRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('connector-forward', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new ConnectorForwardRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_connector_forward_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'connector-forward']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_connector_forward_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => ConnectorForwardRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug(ConnectorForwardRunner::SLUG)), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'attribution', 'by' => 'lab', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'connector-forward');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (ConnectorForwardRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(ConnectorForwardRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('connector-forward', $data['kind']);
            $this->assertSame('attribution', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/ConnectorForward', CliSurfaces::WRITERS);
        $this->assertContains('lanes/connector-forward', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private static function bootIds(string $prefix): array
    {
        $doc = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/lanes/connector-forward/scenarios.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_values(array_filter(array_column($doc['scenarios'], 'id'), static fn (string $id): bool => str_starts_with($id, $prefix)));
    }

    /** @param array<mixed> $values @return list<mixed> */
    private function sorted(array $values): array
    {
        $values = array_values($values);
        sort($values);

        return $values;
    }

    /** @return list<string> sorted check:twin:scenario */
    private function keys(array $out): array
    {
        $keys = array_values(array_unique(array_map(static fn (array $f): string => $f['check'].':'.$f['twin'].':'.($f['scenario'] ?? '-'), $out['findings'])));
        sort($keys);

        return $keys;
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/connector-forward/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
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

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug(ConnectorForwardRunner::SLUG);
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug(ConnectorForwardRunner::SLUG);
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): ConnectorForwardHost
    {
        return new class extends ConnectorForwardHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/connector-forward-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
