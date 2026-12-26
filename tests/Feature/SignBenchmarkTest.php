<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LaneCatalog;
use App\Lab\Sign\SignBriefs;
use App\Lab\Sign\SignChecks;
use App\Lab\Sign\SignPackages;
use App\Lab\Sign\SignRunner;
use App\Lab\Tests\TestSpec;
use Tests\TestCase;

/**
 * `sign`: a quote sent from the starter kit through the candidate fancy-sign,
 * signed by a customer with no account in a headless browser built from the
 * candidate fancy-sign-ui, then verified.
 *
 * tests/Fixtures/sign holds a REAL run of lanes/sign/driver.mjs against the
 * fancy-sign 0.3.0, fine-print 0.8.0 and fancy-sign-ui 0.2.0 candidates (link
 * tokens redacted), with what the host's SignListener received (the hook). Each mutant below is one way the packages could have got
 * the use case wrong, written as the fact the driver would then have recorded;
 * each must fail exactly the step that guards it. A check that passes both the
 * real run and its mutant proves nothing.
 *
 * The run itself is the benchmark (`lab:run sign-quote-v1 --review-policy=checks`).
 */
final class SignBenchmarkTest extends TestCase
{
    /** @return array<string,mixed> */
    private function real(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/sign/result-0.3.0.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string,mixed>> */
    private function requests(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) file_get_contents(base_path('tests/Fixtures/sign/requests-0.3.0.jsonl'))) ?: [] as $line) {
            if (trim($line) !== '') {
                $out[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function hook(): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) file_get_contents(base_path('tests/Fixtures/sign/hook-0.3.0.jsonl'))) ?: [] as $line) {
            if (trim($line) !== '') {
                $out[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $out;
    }

    /** @param callable(array<string, array<string,mixed>>): array<string, array<string,mixed>> $mutate
     * @return list<string> the steps that fail */
    private function failing(callable $mutate, ?array $requests = null, ?array $hook = null): array
    {
        $driver = $this->real();
        $by = [];
        foreach ($driver['scenarios'] as $i => $s) {
            $by[$s['name']] = $i;
        }
        $rows = array_combine(array_keys($by), array_map(fn (int $i) => $driver['scenarios'][$i], $by));
        $rows = $mutate($rows);
        $driver['scenarios'] = array_values($rows);
        $out = SignChecks::evaluate($driver, $requests ?? $this->requests(), $hook ?? $this->hook());

        return array_values(array_unique(array_column($out['failures'], 'check')));
    }

    public function test_the_real_run_passes_every_step(): void
    {
        $out = SignChecks::evaluate($this->real(), $this->requests(), $this->hook());

        $this->assertSame([], $out['failures']);
        $this->assertSame(SignChecks::STEPS, array_column($out['steps'], 'call'));
    }

    public function test_a_per_page_mark_on_the_final_page_fails_exactly_that_step(): void
    {
        $this->assertSame(['per-page-marks-never-on-the-final-page'], $this->failing(function (array $r): array {
            foreach ($r['sender-sends-quote']['envelope']['fields'] as &$f) {
                if (($f['anchor']['every_page'] ?? false) === true) {
                    $f['pages'] = [1, 2, 3];
                }
            }

            return $r;
        }));
    }

    public function test_a_sender_who_overrode_the_org_setting_fails(): void
    {
        $this->assertSame(['sender-sends-quote', 'per-page-marks-never-on-the-final-page'], $this->failing(function (array $r): array {
            $r['sender-sends-quote']['locked_by_org'] = null;
            $r['sender-sends-quote']['envelope']['settings']['per_page'] = 'none';
            $r['sender-sends-quote']['envelope']['fields'] = array_values(array_filter($r['sender-sends-quote']['envelope']['fields'], fn ($f) => ! ($f['anchor']['every_page'] ?? false)));

            return $r;
        }));
    }

    public function test_an_unredacted_wrong_code_fails_exactly_that_step(): void
    {
        $this->assertSame(['view-code-redacts-a-wrong-code'], $this->failing(function (array $r): array {
            $r['signer-ceremony']['wrong_view_code']['ui_error'] = 'otp_wrong';
            $r['signer-ceremony']['wrong_view_code']['exchange']['code'] = 'otp_wrong';

            return $r;
        }));
    }

    public function test_a_view_code_that_signs_fails_exactly_purpose_binding(): void
    {
        $this->assertSame(['accept-code-is-purpose-bound'], $this->failing(function (array $r): array {
            $r['signer-ceremony']['view_code_as_accept'] = ['ui_error' => null, 'step' => 'signed', 'exchange' => ['status' => 200, 'code' => null]];

            return $r;
        }));
    }

    public function test_an_unlabelled_browser_claim_fails_exactly_that_step(): void
    {
        $this->assertSame(['every-page-viewed-as-a-browser-claim'], $this->failing(function (array $r): array {
            foreach ($r['sender-record']['timeline'] as &$t) {
                if ($t['type'] === 'page.viewed') {
                    $t['claim'] = null;
                }
            }

            return $r;
        }));
    }

    public function test_a_document_never_opened_through_the_session_fails(): void
    {
        $this->assertSame(['consent-then-document-opened'], $this->failing(function (array $r): array {
            $r['signer-ceremony']['document_bytes'] = 0;

            return $r;
        }));
    }

    public function test_a_seal_that_does_not_verify_independently_fails_exactly_that_step(): void
    {
        $this->assertSame(['independent-seal-and-chain-verification'], $this->failing(function (array $r): array {
            $r['independent-verification']['genuine']['seal'] = false;

            return $r;
        }));
        $this->assertSame(['independent-seal-and-chain-verification'], $this->failing(function (array $r): array {
            $r['independent-verification']['tampered_events']['chain']['ok'] = true;

            return $r;
        }));
    }

    public function test_a_verifier_that_misses_tampering_fails_exactly_that_step(): void
    {
        $this->assertSame(['verifier-names-each-tampering'], $this->failing(function (array $r): array {
            $r['ui-verifier']['runs']['tampered_events'] = ['ok' => 'true', 'reason' => null, 'error' => null];

            return $r;
        }));
    }

    public function test_a_code_in_the_record_or_a_bare_refusal_fails_exactly_that_step(): void
    {
        $this->assertSame(['no-secret-in-the-record'], $this->failing(function (array $r): array {
            $r['independent-verification']['secrets_in_record']['codes'] = 1;

            return $r;
        }));
        $requests = $this->requests();
        foreach ($requests as &$q) {
            if (($q['status'] ?? 0) >= 400) {
                $q['request_id'] = null;
            }
        }
        $this->assertSame(['no-secret-in-the-record'], $this->failing(fn (array $r) => $r, $requests));
    }

    public function test_a_hook_that_missed_or_repeated_an_event_fails_exactly_that_step(): void
    {
        $missed = $this->hook();
        $missed = array_values(array_filter($missed, fn ($h) => $h['event_type'] !== 'signer.signed'));
        $this->assertSame(['host-hook-once-per-event'], $this->failing(fn (array $r) => $r, hook: $missed));

        $twice = $this->hook();
        $twice[] = $twice[3];
        $this->assertSame(['host-hook-once-per-event'], $this->failing(fn (array $r) => $r, hook: $twice));

        // A package with no hook (0.1.0) delivers nothing, and that is a failure, not a pass.
        $this->assertSame(['host-hook-once-per-event'], $this->failing(fn (array $r) => $r, hook: []));
    }

    public function test_a_request_for_changes_that_ended_the_envelope_or_was_not_chained_fails_exactly_that_step(): void
    {
        // The request ended the ceremony (as if it were a decline).
        $this->assertSame(['changes-requested-keeps-the-envelope-open'], $this->failing(function (array $r): array {
            $r['signer-ceremony']['request_changes']['step_after'] = 'declined';
            $r['signer-ceremony']['request_changes']['sign_button'] = false;

            return $r;
        }));
        // The chain lost the signer's text.
        $this->assertSame(['changes-requested-keeps-the-envelope-open'], $this->failing(function (array $r): array {
            foreach ($r['sender-record']['events'] as &$e) {
                if ($e['type'] === 'signer.requested_changes') {
                    $e['data'] = ['text' => 'something else'];
                }
            }

            return $r;
        }));
        // A UI with no Request changes (fancy-sign-ui before 0.2.0).
        $this->assertSame(['changes-requested-keeps-the-envelope-open'], $this->failing(function (array $r): array {
            $r['signer-ceremony']['request_changes'] = null;

            return $r;
        }));
    }

    public function test_a_missing_scenario_is_reported_never_passed(): void
    {
        $failing = $this->failing(function (array $r): array {
            unset($r['ui-verifier']);

            return $r;
        });
        $this->assertSame(['verifier-names-each-tampering'], $failing);
    }

    public function test_the_benchmark_is_wired(): void
    {
        $this->assertContains(SignRunner::KIND, TestSpec::SITE_KINDS);
        $this->assertContains(SignRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertSame(['fancy-sign-php', 'fine-print'], SignPackages::hostRepos());
        $this->assertSame('@particle-academy/fancy-sign-ui', SignPackages::find('fancy-sign-ui')['name']);
        $this->assertSame(['fancy-sign-php', 'fine-print', 'fancy-sign-ui'], SignRunner::MUST_LOAD);
        $this->assertSame('sign-quote-v1', SignBriefs::all()[0]['slug']);
    }
}
