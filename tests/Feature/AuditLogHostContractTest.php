<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\LaravelHost\AuditLogChecks;
use App\Lab\LaravelHost\LaravelHostPackages;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Hand-written checker controls; these synthetic observations are never native capture evidence. */
final class AuditLogHostContractTest extends TestCase
{
    public function test_the_selected_package_is_installable_and_its_reference_is_zero_paid(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-audit-log', 'repo' => 'fancy-audit-log'],
            (new CandidateInstaller)->resolve('fancy-audit-log'));
        $this->assertSame('audit-log-host-v1', LaravelHostPackages::spec('fancy-audit-log')['slug']);
        $this->assertContains('audit-log-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_complete_independent_observations_pass_all_checks(): void
    {
        $out = AuditLogChecks::evaluate(self::good());
        $this->assertSame([], $out['failures']);
        $this->assertSame(AuditLogChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertNotContains(false, array_column($out['steps'], 'pass'));
    }

    public static function defects(): array
    {
        return [
            'failed sign-in accepted' => ['auth-events', ['live', 'tenants', 'tenant-a', 'failed', 'status'], 200],
            'failed sign-in authenticated anyway' => ['auth-events', ['live', 'tenants', 'tenant-a', 'failed_business', 'status'], 201],
            'successful sign-in not recorded' => ['auth-events', ['live', 'tenants', 'tenant-b', 'events', 'body'], '{"entries":[]}'],
            'business change not saved' => ['auth-events', ['live', 'tenants', 'tenant-a', 'business', 'status'], 500],
            'business row was never updated' => ['auth-events', ['live', 'tenants', 'tenant-a', 'business', 'body'], '{"invoice":{"status":"draft","tenant":"tenant-a"}}'],
            'foreign entries leaked in own page' => ['tenant-isolation', ['live', 'tenants', 'tenant-a', 'events', 'body'], '{"entries":[{"event":"auth.signed_in","chain":"t:tenant-b"}]}'],
            'malformed event envelope' => ['auth-events', ['live', 'tenants', 'tenant-a', 'events', 'body'], '{"entries":"not an array"}'],
            'missing SQL snapshot' => ['erasure', ['inproc', 'scenarios', 'erase-restore', 'after_tables', 'audit_log_inbox'], null],
            'salt kept after erasure' => ['erasure', ['inproc', 'scenarios', 'erase-restore', 'after_tables', 'audit_log_personal', 0, 'salt'], 'before'],
            'tenant can read foreign log' => ['tenant-isolation', ['live', 'tenants', 'tenant-a', 'foreign', 'status'], 200],
            'default policy allows reads' => ['read-policy', ['live', 'tenants', 'tenant-a', 'unbound', 'status'], 200],
            'clean chain does not verify' => ['verification', ['inproc', 'scenarios', 'verify-tamper', 'clean', 'exit'], 1],
            'changed row is accepted' => ['tamper-detection', ['inproc', 'scenarios', 'verify-tamper', 'tampered', 'exit'], 0],
            'wrong entry named' => ['tamper-detection', ['inproc', 'scenarios', 'verify-tamper', 'tampered', 'output'], '[t:tenant-a] FAILED at entry 8: hash_mismatch'],
            'nothing was changed in SQL' => ['tamper-detection', ['inproc', 'scenarios', 'verify-tamper', 'after_body'], 'original'],
            'erased personal value remains in table' => ['erasure', ['inproc', 'scenarios', 'erase-restore', 'after_tables', 'audit_log_personal', 0, 'value'], 'erasure-target@example.test'],
            'erasure breaks the chain' => ['erasure', ['inproc', 'scenarios', 'erase-restore', 'erased_verify', 'exit'], 1],
            'restored erased value passes' => ['erasure-restoration', ['inproc', 'scenarios', 'erase-restore', 'restored_verify', 'exit'], 0],
            'wrong problem for erased value' => ['erasure-restoration', ['inproc', 'scenarios', 'erase-restore', 'restored_verify', 'output'], 'FAILED at entry 1: hash_mismatch'],
            'backup identity never restored' => ['erasure-restoration', ['inproc', 'scenarios', 'erase-restore', 'restored_row', 'person_id'], 'not-the-original'],
            'prune removes nothing' => ['pruning', ['inproc', 'scenarios', 'prune', 'after_count'], 3],
            'prune breaks verify' => ['pruning', ['inproc', 'scenarios', 'prune', 'verify', 'exit'], 1],
            'host did not boot' => ['host-boots', ['host_boots', 'status'], 500],
            'version is missing' => ['versions', ['inproc', 'versions', 'fancy-audit-log', 'installed'], false],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_planted_observation_defect_is_red(string $check, array $path, mixed $value): void
    {
        $run = self::good();
        $at = &$run;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertContains($check, array_column(AuditLogChecks::evaluate($run)['failures'], 'check'));
    }

    public function test_missing_capture_or_driver_failure_never_passes(): void
    {
        $this->assertNotEmpty(AuditLogChecks::evaluate([])['failures']);
        $run = self::good();
        $run['errors'] = ['driver exited 7 after writing plausible JSON'];
        $this->assertContains('capture', array_column(AuditLogChecks::evaluate($run)['failures'], 'check'));
    }

    public function test_a_failed_browser_login_redirect_requires_an_unauthenticated_probe_and_a_refused_event(): void
    {
        $run = self::good();
        $run['base'] = 'http://127.0.0.1:1234';
        foreach ($run['live']['tenants'] as &$tenant) {
            $tenant['failed'] = ['status' => 302, 'location' => $run['base'].'/__lab/audit-log'];
            $tenant['failed_business'] = ['status' => 401];
        }
        unset($tenant);
        $this->assertSame([], AuditLogChecks::evaluate($run)['failures']);
        $run['live']['tenants']['tenant-a']['failed_business']['status'] = 201;
        $this->assertContains('auth-events', array_column(AuditLogChecks::evaluate($run)['failures'], 'check'));
    }

    public function test_documented_erased_pseudonyms_must_match_the_erasure_table_and_never_the_original_identity(): void
    {
        $run = self::good();
        $erasure = &$run['inproc']['scenarios']['erase-restore'];
        $pseudonym = str_repeat('a', 64);
        $erasure['after_tables']['audit_log_erased'][0]['pseudonym'] = $pseudonym;
        foreach ($erasure['after_tables']['audit_log_personal'] as &$row) {
            $row['person_type'] = 'erased';
            $row['person_id'] = $pseudonym;
        }
        unset($row);
        $this->assertSame([], AuditLogChecks::evaluate($run)['failures']);
        $erasure['after_tables']['audit_log_personal'][0]['person_id'] = '31';
        $this->assertContains('erasure', array_column(AuditLogChecks::evaluate($run)['failures'], 'check'));
    }

    private static function good(): array
    {
        $reply = static fn (int $status, array $body = []): array => ['status' => $status, 'body' => json_encode($body)];
        $tenants = [];
        foreach (['tenant-a', 'tenant-b'] as $tenant) {
            $entries = array_map(static fn (string $event): array => ['event' => $event, 'chain' => 't:'.$tenant, 'outcome' => $event === 'auth.sign_in_failed' ? 'refused' : 'succeeded'],
                ['auth.sign_in_failed', 'auth.signed_in', 'invoice.approved']);
            $tenants[$tenant] = ['failed' => $reply(422), 'failed_business' => $reply(401), 'login' => $reply(200), 'business' => $reply(201, ['invoice' => ['status' => 'approved', 'tenant' => $tenant]]),
                'unbound' => $reply(403), 'foreign' => $reply(403), 'events' => $reply(200, ['entries' => $entries])];
        }

        return ['fixture_visible' => true, 'host_boots' => ['status' => 200, 'health_page' => true], 'live' => ['tenants' => $tenants],
            'inproc' => ['versions' => ['fancy-audit-log' => ['installed' => true, 'changelog' => '0.1.0']], 'scenarios' => [
                'verify-tamper' => ['clean' => ['exit' => 0, 'output' => 'verified to entry 1'], 'row' => ['seq' => 1, 'chain' => 't:tenant-a'],
                    'before_body' => 'original', 'after_body' => 'changed', 'tampered' => ['exit' => 1, 'output' => '[t:tenant-a] FAILED at entry 1: hash_mismatch']],
                'erase-restore' => ['person' => '31', 'markers' => ['erasure-target@example.test', 'Erasure Target'],
                    'before_tables' => ['audit_log_chains' => [], 'audit_log_inbox' => [], 'audit_log_entries' => [], 'audit_log_erased' => [],
                        'audit_log_personal' => [['id' => 1, 'value' => 'erasure-target@example.test', 'salt' => 'before', 'person_type' => 'user', 'person_id' => '31'],
                            ['id' => 2, 'value' => 'Erasure Target', 'salt' => 'before', 'person_type' => 'user', 'person_id' => '31']]],
                    'after_tables' => ['audit_log_chains' => [], 'audit_log_inbox' => [], 'audit_log_entries' => [],
                        'audit_log_personal' => [['id' => 1, 'value' => null, 'salt' => null, 'person_id' => null, 'erased_by' => 'erasure-entry'],
                            ['id' => 2, 'value' => null, 'salt' => null, 'person_id' => null, 'erased_by' => 'erasure-entry']], 'audit_log_erased' => [['who' => 'digest']]],
                    'erased_verify' => ['exit' => 0, 'output' => 'verified to entry 2'], 'restored_value' => 'erasure-target@example.test',
                    'restored_row' => ['id' => 1, 'value' => 'erasure-target@example.test', 'salt' => 'before', 'person_type' => 'user', 'person_id' => '31'],
                    'restored_verify' => ['exit' => 1, 'output' => 'FAILED at entry 1: erasure_undone']],
                'prune' => ['before_count' => 3, 'after_count' => 2, 'before_seq' => [1, 2, 3], 'after_seq' => [3, 4],
                    'dry_run' => ['exit' => 0, 'output' => 'Would remove 2 entries'], 'pruned' => ['exit' => 0, 'output' => 'Removed 2 entries'],
                    'verify' => ['exit' => 0, 'output' => 'verified to entry 4']],
            ]]];
    }
}
