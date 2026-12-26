<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\HttpGuard\EnvelopeSchema;
use App\Lab\HttpGuard\HttpGuardBriefs;
use App\Lab\HttpGuard\HttpGuardChecks;
use App\Lab\HttpGuard\HttpGuardPackages;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\HttpGuard\HttpGuardScenarios;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Sidecar\SidecarHost;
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
 * `http-guard`: the request guards and the one error envelope of
 * fancy-conformance suites/http/SPEC.md, over a REAL Laravel host (the starter
 * kit with particle-academy/fancy-http-guard) and a REAL FastAPI host
 * (fancy-http-guard on PyPI's name), each behind a small HTTP server of the
 * lab's own that counts the body bytes the application pulled, and then the
 * npm normaliser (@particle-academy/fancy-http-errors), run in Node over the
 * responses both hosts actually sent.
 *
 * The runs under tests/Fixtures/http-guard are REAL captures
 * (HttpGuardRunner::capture): `good` at the candidates' commits, and one per
 * deliberately broken host, each a copy of a candidate with one defect patched
 * in (the patch is named in the fixture's `sabotage`). Each broken host fails
 * a stated set of checks and the good one fails none: a check that passes every
 * host proves nothing. Every check also has a mutant that fails exactly it.
 *
 * The run itself is the benchmark (`lab:run http-guard-envelope-v1 --review-policy=checks`).
 */
final class HttpGuardBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = HttpGuardChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(HttpGuardChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(HttpGuardChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_good_run_is_a_real_capture_of_both_hosts_and_the_normaliser(): void
    {
        $run = $this->real('good');
        $ids = array_column(HttpGuardScenarios::all(), 'id');
        foreach (['laravel', 'fastapi'] as $host) {
            $this->assertSame($ids, array_keys($run['hosts'][$host]['responses']), $host);
            $this->assertSame($ids, array_keys($run['normalised'][$host]), $host);
        }
        $this->assertSame('none', $run['sabotage']);
        foreach (['laravel', 'fastapi', 'npm'] as $leg) {
            $this->assertMatchesRegularExpression('/^0\.\d+\.\d+/', (string) $run['versions'][$leg]['version'], $leg);
        }
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // The Laravel renderer echoes the exception's text into the 500s.
            // The normaliser still shows the fixed sentence: it never reads a 5xx body.
            'exception text echoed in a 500' => ['laravel-echoes-exception', ['no-exception-text', 'renderer-verdicts', 'cross-host-parity']],
            // The FastAPI envelope carries a fresh id, not the response header's.
            // The 5xx sentences still quote the header's id, so no-exception-text
            // holds; the normaliser falls back to the body's id only where the
            // profile's header is not x-request-id (rid-custom-header), and fails there.
            'requestId does not match the header' => ['fastapi-request-id-mismatch', ['guard-verdicts', 'request-id', 'renderer-verdicts', 'cross-host-parity', 'normaliser-fastapi']],
            // The FastAPI guard reads the whole body before it refuses: every
            // answer is still right, and only the byte counter can tell.
            'the guard reads the body before refusing' => ['fastapi-reads-body-first', ['refused-unread']],
            // The Laravel guard answers a declared oversize body with a 400.
            'a wrong status for an oversize body' => ['laravel-wrong-status', ['guard-verdicts', 'cross-host-parity', 'normaliser-laravel']],
            // exceptions() is not wired: Laravel renders its own (debug) JSON, so
            // the normaliser is fed non-envelope bodies. It recovers the sentence
            // for most of them, but not the public 503 Laravel answered as a 500.
            'no envelope: Laravel renders its own errors' => ['laravel-no-envelope', ['envelope-schema', 'request-id', 'validation-errors', 'no-exception-text', 'retry-after', 'renderer-verdicts', 'cross-host-parity', 'normaliser-laravel']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_checks(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertNotSame('none', $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(HttpGuardChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact a host or the normaliser recorded, and must
     * fail exactly the checks named. Most fail one; where a single fact is
     * judged by two rules (a body that is both off-golden and off-schema), the
     * set says so rather than the mutant being bent to fit.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        $body = static function (array &$r, string $host, string $id, callable $edit): void {
            $decoded = json_decode($r['hosts'][$host]['responses'][$id]['body'], true);
            $edit($decoded);
            $r['hosts'][$host]['responses'][$id]['body'] = json_encode($decoded, JSON_UNESCAPED_SLASHES);
        };

        return [
            // An error status on a pass is judged as an error: no envelope, no requestId.
            'a pass answered 400' => [['guard-verdicts', 'envelope-schema', 'request-id'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['pass-small']['status'] = 400;
                $r['hosts']['fastapi']['responses']['pass-small']['status'] = 400;
            }],
            'a 413 without its limit' => [['guard-verdicts'], static function (array &$r) use ($body): void {
                foreach (['laravel', 'fastapi'] as $h) {
                    $body($r, $h, 'cl-over', static function (array &$b): void {
                        unset($b['limit']);
                    });
                }
            }],
            'one body byte pulled before a refusal' => [['refused-unread'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['cl-over']['app_read'] = 1;
            }],
            'a bounded read that read it all' => [['refused-unread'], static function (array &$r): void {
                $r['hosts']['fastapi']['responses']['chunked-over']['app_read'] = 4096;
            }],
            'a pass that did not read its body' => [['refused-unread'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['pass-small']['app_read'] = 0;
            }],
            'an envelope with an extra member' => [['envelope-schema', 'renderer-verdicts'], static function (array &$r) use ($body): void {
                foreach (['laravel', 'fastapi'] as $h) {
                    $body($r, $h, 'http-410', static function (array &$b): void {
                        $b['trace'] = 'x';
                    });
                }
            }],
            'an error served as text/html' => [['envelope-schema', 'renderer-verdicts', 'cross-host-parity'], static function (array &$r): void {
                $r['hosts']['fastapi']['responses']['http-404-bare']['headers']['content-type'] = 'text/html';
            }],
            'a pass with no request id header' => [['request-id'], static function (array &$r): void {
                unset($r['hosts']['laravel']['responses']['pass-small']['headers']['x-request-id']);
            }],
            'an untrusted inbound id reused' => [['request-id'], static function (array &$r): void {
                $r['hosts']['fastapi']['responses']['rid-untrusted']['headers']['x-request-id'] = 'abc-123';
            }],
            'two responses with one id' => [['request-id'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['text-not-scanned']['headers']['x-request-id'] = $r['hosts']['laravel']['responses']['pass-small']['headers']['x-request-id'];
            }],
            // A top-level field is schema-valid (the schema allows `field`); only
            // the golden and the 422 rule refuse it.
            'a 422 with a top-level field' => [['guard-verdicts', 'validation-errors'], static function (array &$r) use ($body): void {
                foreach (['laravel', 'fastapi'] as $h) {
                    $body($r, $h, 'nan', static function (array &$b): void {
                        $b['field'] = 'items.0';
                    });
                }
            }],
            'an exception text in a header' => [['no-exception-text'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['crash']['headers']['x-debug'] = 'SQLSTATE[42S02]';
                $r['hosts']['laravel']['responses']['crash']['raw'] .= "\r\nx-debug: SQLSTATE[42S02]";
            }],
            'a Retry-After with no retryAfter' => [['retry-after'], static function (array &$r): void {
                $r['hosts']['laravel']['responses']['http-410']['headers']['retry-after'] = '5';
                $r['hosts']['fastapi']['responses']['http-410']['headers']['retry-after'] = '5';
            }],
            'a 409 rewritten' => [['renderer-verdicts'], static function (array &$r): void {
                unset($r['hosts']['laravel']['responses']['response-409-location']['headers']['x-inertia-location']);
                unset($r['hosts']['fastapi']['responses']['response-409-location']['headers']['x-inertia-location']);
            }],
            // Nothing else looks at a pass's headers beyond its request id.
            'hosts disagree on a pass' => [['cross-host-parity'], static function (array &$r): void {
                $r['hosts']['fastapi']['responses']['pass-small']['headers']['retry-after'] = '5';
            }],
            'a Laravel normalisation off by a word' => [['normaliser-laravel'], static function (array &$r): void {
                $r['normalised']['laravel']['http-410']['sentence'] = 'This invite has expired!';
            }],
            'a FastAPI normalisation with fields on a 5xx' => [['normaliser-fastapi'], static function (array &$r): void {
                $r['normalised']['fastapi']['crash']['fields'] = ['x' => 'y'];
            }],
            'a normaliser that answered a pass' => [['normaliser-fastapi'], static function (array &$r): void {
                $r['normalised']['fastapi']['pass-small'] = ['status' => 200, 'code' => 'ok', 'sentence' => 'ok', 'fields' => [], 'retryAfter' => null, 'requestId' => null];
            }],
            'no npm version recorded' => [['versions'], static function (array &$r): void {
                $r['versions']['npm']['version'] = null;
            }],
        ];
    }

    /** @param list<string> $checks */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_checks(array $checks, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($checks, $this->failed(HttpGuardChecks::evaluate($run)));
    }

    public function test_every_check_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$checks]) {
            if (count($checks) === 1) {
                $alone[] = $checks[0];
            }
        }
        // envelope-schema and validation-errors judge rules every golden also
        // obeys, so a mutant of a recorded body breaks the golden too; the
        // broken-host runs (laravel-no-envelope) fail both on real responses.
        // Every other check has a mutant that fails it alone.
        $this->assertSame(array_values(array_diff(HttpGuardChecks::STEPS, ['envelope-schema', 'validation-errors'])), array_values(array_intersect(HttpGuardChecks::STEPS, $alone)));
    }

    public function test_a_scenario_never_observed_fails_and_a_capture_error_fails(): void
    {
        $run = $this->real('good');
        unset($run['hosts']['fastapi']['responses']['cl-over']);
        $out = HttpGuardChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'guard-verdicts')['pass']);
        $this->assertStringContainsString('never observed', implode(' ', $this->step($out, 'guard-verdicts')['problems']));
        $this->assertFalse($this->step($out, 'cross-host-parity')['pass']);

        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], HttpGuardChecks::evaluate($run)['failures']);
    }

    public function test_an_empty_run_passes_nothing(): void
    {
        $out = HttpGuardChecks::evaluate([]);

        $this->assertSame(HttpGuardChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    // --------------------------------------------------- the spec's own data

    public function test_the_schema_is_a_byte_copy_of_the_spec_and_its_validator_discriminates(): void
    {
        $this->assertSame('af4fc3e4bbd9dc29fa32cb3a6ea8d7285d84036a7b5e52daa47e29d8e6516509', hash_file('sha256', base_path('lanes/http-guard/envelope.schema.json')));

        $ok = ['error' => 'body_too_large', 'message' => 'Too large.', 'limit' => ['name' => 'maxBodyBytes', 'max' => 16, 'actual' => 32], 'requestId' => 'r-1'];
        $this->assertSame([], EnvelopeSchema::problems($ok));
        $this->assertSame([], EnvelopeSchema::problems(['error' => 'validation_failed', 'message' => 'x', 'errors' => [['error' => 'not_finite', 'message' => 'y', 'field' => 'a.0']], 'requestId' => 'r']));

        $bad = [
            'missing requestId' => ['error' => 'gone', 'message' => 'x'],
            'an extra member' => ['error' => 'gone', 'message' => 'x', 'requestId' => 'r', 'trace' => []],
            'a code that is not snake_case' => ['error' => 'Bad Code', 'message' => 'x', 'requestId' => 'r'],
            'an empty message' => ['error' => 'gone', 'message' => '', 'requestId' => 'r'],
            'a long message' => ['error' => 'gone', 'message' => str_repeat('x', 301), 'requestId' => 'r'],
            'an unsafe request id' => ['error' => 'gone', 'message' => 'x', 'requestId' => 'a b'],
            'an empty errors list' => ['error' => 'validation_failed', 'message' => 'x', 'errors' => [], 'requestId' => 'r'],
            'an item with an extra member' => ['error' => 'validation_failed', 'message' => 'x', 'errors' => [['error' => 'a', 'message' => 'y', 'x' => 1]], 'requestId' => 'r'],
            'a negative retryAfter' => ['error' => 'rate_limited', 'message' => 'x', 'retryAfter' => -1, 'requestId' => 'r'],
            'a float limit' => ['error' => 'body_too_large', 'message' => 'x', 'limit' => ['name' => 'maxBodyBytes', 'max' => 1.5], 'requestId' => 'r'],
            'a list, not an object' => [['error' => 'gone']],
        ];
        foreach ($bad as $why => $value) {
            $this->assertNotSame([], EnvelopeSchema::problems($value), $why);
        }
    }

    public function test_every_scenario_is_a_conformance_row_with_a_normalised_expectation(): void
    {
        $doc = HttpGuardScenarios::load();
        $this->assertSame('fancy-conformance', $doc['source']['repo']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $doc['source']['commit']);

        $ids = [];
        foreach (HttpGuardScenarios::all() as $s) {
            $ids[] = $s['id'];
            $this->assertMatchesRegularExpression('#^request-guards/\d{4}-#', $s['row'], $s['id']);
            $this->assertArrayHasKey($s['profile'], $doc['profiles'], $s['id']);
            if ($s['group'] === 'guard') {
                $this->assertArrayHasKey($s['route'], $doc['routes'], $s['id']);
            } else {
                $this->assertArrayHasKey(substr($s['route'], strlen('throw/')), $doc['throws'], $s['id']);
            }
            if (($s['expect']['pass'] ?? false) === true) {
                $this->assertNull($s['normalised'], $s['id']);
            } else {
                $this->assertIsArray($s['normalised'], $s['id']);
                $this->assertSame($s['expect']['status'], $s['normalised']['status'], $s['id']);
            }
        }
        $this->assertSame(array_values(array_unique($ids)), $ids);
        // Both refusal kinds of SPEC 3.2 step 1 are here: unread, and bounded.
        $reads = array_count_values(array_filter(array_map(static fn (array $s): ?string => $s['expect']['bodyRead'] ?? null, HttpGuardScenarios::all())));
        $this->assertGreaterThanOrEqual(4, $reads['none'] ?? 0);
        $this->assertGreaterThanOrEqual(2, $reads['bounded'] ?? 0);
        $this->assertGreaterThanOrEqual(5, $reads['whole'] ?? 0);
    }

    // -------------------------------------------------- candidates and host

    public function test_the_lab_knows_where_each_package_goes(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-http-guard', 'repo' => 'fancy-http-guard'],
            (new CandidateInstaller)->resolve('fancy-http-guard'));
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-http-guard', 'repo' => 'fancy-http-guard-py'],
            (new CandidateInstaller)->resolve('fancy-http-guard-py'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-http-errors', 'repo' => 'fancy-http-errors'],
            (new CandidateInstaller)->resolve('fancy-http-errors'));
        $this->assertSame(['fancy-http-guard', 'fancy-http-guard-py', 'fancy-http-errors'], array_keys(HttpGuardPackages::all()));
        $this->assertSame(['fancy-http-guard', 'fancy-http-guard-py', 'fancy-http-errors'], HttpGuardRunner::MUST_LOAD);
    }

    public function test_the_host_refuses_without_the_candidate_and_keys_on_its_commit(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $host = SidecarHost::forHttpGuard($root);
        $this->assertSame('fancy-http-guard', $host->repo());

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-http-guard', $e->getMessage());
        }

        $state = ['fancy-http-guard' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-http-guard', 'kind' => 'host-path',
            'path' => $root.'/tree-a', 'commit' => str_repeat('a', 40), 'version' => '0.1.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertSame([], array_diff_key(SidecarHost::forHttpGuard($root)->labCandidatesRecord(), ['fancy-http-guard' => true]));
    }

    public function test_the_runner_refuses_without_the_candidates(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.http_guard.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => HttpGuardRunner::REFERENCE], 'checks');

        $report = (new HttpGuardRunner(SidecarHost::forHttpGuard($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-http-guard', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_an_http_guard_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('http-guard', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(HttpGuardRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(HttpGuardRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = HttpGuardBriefs::find('http-guard-envelope-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'http-guard', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, HttpGuardRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-http-guard 0.1.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => HttpGuardRunner::REFERENCE], 'model');
        $report = (new HttpGuardRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('http-guard', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new HttpGuardRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_an_http_guard_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'http-guard']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_an_http_guard_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => HttpGuardRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('http-guard-envelope-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'guard-verdicts', 'by' => 'lab', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'http-guard');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (HttpGuardRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(HttpGuardRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('http-guard', $data['kind']);
            $this->assertSame('guard-verdicts', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/HttpGuard', CliSurfaces::WRITERS);
        $this->assertContains('lanes/http-guard', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/http-guard/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array{steps: list<array<string,mixed>>} $out
     * @return array<string,mixed> */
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
        $row = (new LabTests)->findBySlug('http-guard-envelope-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('http-guard-envelope-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): SidecarHost
    {
        return new class(null, 'fancy-http-guard', 'lab.http_guard.root') extends SidecarHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/http-guard-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
