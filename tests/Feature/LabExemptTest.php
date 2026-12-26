<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabExemption;
use App\Lab\Certify\LabKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * `lab:exempt <package> --reason=...` signs and publishes an EXEMPTION from the
 * lab-certificate gate at `<package>/exempt.json`; `--revoke` publishes a signed
 * `revoked: true` record over it. `lab:certify --coverage` lists the standing
 * ones in their own section.
 */
final class LabExemptTest extends TestCase
{
    use RefreshDatabase;

    private LabCertificateRemote $remote;

    private string $publicKey;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();

        $pair = sodium_crypto_sign_keypair();
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->remote = new LabCertificateRemote(storage_path('framework/testing/lab-exempt-'.bin2hex(random_bytes(4))));
        $this->keyFile = $this->remote->root.'/lab-cert-keys.json';
        LabKeys::forSingleKey($this->publicKey)->write($this->keyFile);

        config([
            'lab.certify.secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'lab.certify.keys_path' => $this->keyFile,
        ]);
    }

    protected function tearDown(): void
    {
        $this->remote->remove();

        parent::tearDown();
    }

    public function test_it_publishes_a_signed_exemption_with_a_distinct_shape(): void
    {
        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'tooling, not part of the kit'])
            ->expectsOutputToContain('EXEMPT')
            ->assertSuccessful();

        $record = $this->remote->publishedFile('docs-mcp/exempt.json');
        $this->assertNotNull($record, 'the exemption did not reach the remote');
        $this->assertTrue(CertificateSigner::verify($record, $this->publicKey));
        $this->assertNull(LabExemption::refusal($record, 'docs-mcp', LabKeys::forSingleKey($this->publicKey)));
        $this->assertSame(LabKeys::keyId($this->publicKey), $record['key_id'], 'An exemption names the key that signed it.');

        $this->assertSame(1, $record['v']);
        $this->assertSame('exemption', $record['kind']);
        $this->assertSame('docs-mcp', $record['package']);
        $this->assertSame('tooling, not part of the kit', $record['reason']);
        $this->assertFalse($record['revoked']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $record['lab_commit']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $record['issued_at']);
        // Nothing a certificate check could read as a certificate.
        $this->assertArrayNotHasKey('version', $record);
        $this->assertArrayNotHasKey('commit', $record);
        $this->assertArrayNotHasKey('tests', $record);
    }

    public function test_it_refuses_an_empty_or_missing_reason_and_publishes_nothing(): void
    {
        $before = $this->remote->count();

        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => '   '])
            ->expectsOutputToContain('needs a reason')
            ->assertFailed();
        $this->artisan('lab:exempt', ['package' => 'docs-mcp'])
            ->expectsOutputToContain('needs a reason')
            ->assertFailed();

        $this->assertSame($before, $this->remote->count());
        $this->assertNull($this->remote->publishedFile('docs-mcp/exempt.json'));
    }

    public function test_it_refuses_a_package_name_outside_the_pattern(): void
    {
        foreach (['../etc', '@particle-academy/docs-mcp', 'Docs-MCP', '-docs', ''] as $bad) {
            $this->artisan('lab:exempt', ['package' => $bad, '--reason' => 'r'])
                ->expectsOutputToContain('repo name')
                ->assertFailed();
        }

        $this->assertSame(1, $this->remote->count());
    }

    public function test_it_refuses_without_a_signing_key(): void
    {
        config(['lab.certify.secret_key' => '']);

        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'r'])
            ->expectsOutputToContain('LAB_CERT_SECRET_KEY')
            ->assertFailed();

        $this->assertNull($this->remote->publishedFile('docs-mcp/exempt.json'));
    }

    public function test_revoke_publishes_a_signed_revoked_record_over_the_exemption(): void
    {
        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'tooling'])->assertSuccessful();

        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--revoke' => true, '--reason' => 'now part of the kit'])
            ->expectsOutputToContain('REVOKED')
            ->assertSuccessful();

        $record = $this->remote->publishedFile('docs-mcp/exempt.json');
        $this->assertTrue(CertificateSigner::verify($record, $this->publicKey));
        $this->assertTrue($record['revoked']);
        $this->assertSame('now part of the kit', $record['reason']);
        $this->assertSame('revoked', LabExemption::refusal($record, 'docs-mcp', LabKeys::forSingleKey($this->publicKey)));
    }

    public function test_revoke_needs_a_reason_and_a_standing_exemption(): void
    {
        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--revoke' => true, '--reason' => 'x'])
            ->expectsOutputToContain('no standing exemption')
            ->assertFailed();

        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'tooling'])->assertSuccessful();
        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--revoke' => true])
            ->expectsOutputToContain('needs a reason')
            ->assertFailed();

        $this->assertFalse($this->remote->publishedFile('docs-mcp/exempt.json')['revoked']);
    }

    public function test_a_failed_push_refuses_and_leaves_nothing_behind(): void
    {
        $this->remote->rejectPushes();

        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'tooling'])
            ->expectsOutputToContain('NOT published')
            ->assertFailed();

        $this->assertNull($this->remote->publishedFile('docs-mcp/exempt.json'));
        $this->assertFileDoesNotExist($this->remote->clone.'/docs-mcp/exempt.json');
    }

    public function test_coverage_lists_standing_exemptions_in_their_own_section_with_the_reason(): void
    {
        $this->artisan('lab:exempt', ['package' => 'docs-mcp', '--reason' => 'docs tooling, not the kit'])->assertSuccessful();
        $this->artisan('lab:exempt', ['package' => 'review-kit', '--reason' => 'internal review tool'])->assertSuccessful();
        $this->artisan('lab:exempt', ['package' => 'review-kit', '--revoke' => true, '--reason' => 'joined the kit'])->assertSuccessful();

        // Forged: right shape, signed by another key, pushed straight to the remote.
        $other = sodium_crypto_sign_keypair();
        $forged = CertificateSigner::fromSecretKey(sodium_crypto_sign_secretkey($other))
            ->sign(LabExemption::record('fancy-forged', 'forged', false, str_repeat('a', 40), '2026-11-11T00:00:00Z'));
        $this->remote->pushFile('fancy-forged/exempt.json', json_encode($forged));

        // The whole output, not per-write expectations: a table row is one write
        // carrying both the package and its reason.
        $this->assertSame(0, Artisan::call('lab:certify', ['--coverage' => true]));
        $out = Artisan::output();
        $section = substr($out, (int) strpos($out, 'Exempt from the lab gate (lab:exempt)'));

        $this->assertStringContainsString('Exempt from the lab gate (lab:exempt)', $out);
        $this->assertMatchesRegularExpression('/docs-mcp\s*\|\s*docs tooling, not the kit/', $section);
        $this->assertStringNotContainsString('internal review tool', $out, 'a revoked exemption is not standing');
        $this->assertStringNotContainsString('joined the kit', $out);
        $this->assertStringNotContainsString('fancy-forged', $out, 'a forged exemption is not listed');
        $this->assertStringNotContainsString('review-kit', $section);
    }

    public function test_the_unsigned_record_refuses_a_bad_package_or_empty_reason(): void
    {
        $this->expectExceptionMessage('needs a reason');
        LabExemption::record('docs-mcp', "\n ", false, str_repeat('a', 40), '2026-11-11T00:00:00Z');
    }
}
