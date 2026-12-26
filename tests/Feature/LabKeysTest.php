<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabExemption;
use App\Lab\Certify\LabKeys;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * The lab's certificate key LIST (`lab-cert-keys.json`), and rotation
 * (2026-11-18, q_abd9560c: the first secret key leaked into transcripts).
 *
 * A record names its key by `key_id`; one with none resolves to the single
 * `unlabelled` key. A retired key verifies only the signatures it had already
 * made: `issued_at` is written by whoever holds the key, so a window alone would
 * let the leaked key sign a certificate dated before the cutover. The same rules
 * as `.ai/tools/verify-lab-cert.mjs`, which has the same cases.
 */
final class LabKeysTest extends TestCase
{
    private const T = '2026-11-18T09:00:00Z';

    private const BEFORE = '2026-11-12T10:00:00Z';

    private const AFTER = '2026-11-19T10:00:00Z';

    /** @return array{0:string,1:string} [secret, public] */
    private function pair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair)];
    }

    /** @return array<string,mixed> */
    private function cert(array $over = []): array
    {
        return $over + [
            'v' => 1, 'package' => 'holy-sheet', 'version' => '2.11.0', 'commit' => str_repeat('a', 40), 'ecosystem' => 'packagist',
            'tests' => [['id' => 'test-1', 'result' => 'pass', 'run_id' => 1]], 'paid_runs' => 0,
            'lab_commit' => str_repeat('b', 40), 'issued_at' => self::BEFORE,
        ];
    }

    /** A signature made the way records made BEFORE key ids were: no key_id in the body. */
    private function legacySign(array $record, string $secret): array
    {
        return $record + ['signature' => base64_encode(sodium_crypto_sign_detached(CertificateSigner::canonical($record), $secret))];
    }

    public function test_the_signer_puts_its_own_key_id_inside_the_signed_body(): void
    {
        [$secret, $public] = $this->pair();
        $signed = CertificateSigner::fromSecretKey($secret)->sign($this->cert());

        $this->assertSame(LabKeys::keyId($public), $signed['key_id']);
        $this->assertMatchesRegularExpression('/^ed25519:[0-9a-f]{16}$/', $signed['key_id']);
        $this->assertTrue(CertificateSigner::verify($signed, $public));

        $moved = $signed;
        $moved['key_id'] = 'ed25519:0000000000000000';
        $this->assertFalse(CertificateSigner::verify($moved, $public), 'The key id is signed; changing it breaks the signature.');
    }

    public function test_rotation_keeps_every_old_record_and_refuses_anything_new_from_the_old_key(): void
    {
        [$oldSecret, $oldPublic] = $this->pair();
        [$newSecret, $newPublic] = $this->pair();

        $oldCert = $this->legacySign($this->cert(), $oldSecret);
        $oldExempt = $this->legacySign(LabExemption::record('docs-mcp', 'tooling', false, str_repeat('c', 40), self::BEFORE), $oldSecret);
        $junk = ['package' => 'x', 'signature' => base64_encode(str_repeat('z', 64)), 'issued_at' => self::BEFORE];

        $before = LabKeys::forSingleKey($oldPublic);
        $this->assertNull($before->refusal($oldCert));

        $keys = $before->rotate($newPublic, self::T, [$oldCert, $oldExempt, $junk]);
        $oldId = LabKeys::keyId($oldPublic);
        $newId = LabKeys::keyId($newPublic);

        $doc = $keys->document();
        $this->assertSame([$oldId, $newId], array_column($doc['keys'], 'id'));
        $this->assertSame(self::T, $doc['keys'][0]['not_after']);
        $this->assertCount(2, $doc['keys'][0]['frozen_signatures'], 'Only records that verified are frozen in, never junk.');
        $this->assertTrue($doc['keys'][0]['unlabelled']);
        $this->assertSame(self::T, $doc['keys'][1]['not_before']);
        $this->assertNull($doc['keys'][1]['not_after']);

        // Already published: still verifies. Nothing was re-signed.
        $this->assertNull($keys->refusal($oldCert));
        $this->assertNull($keys->refusal($oldExempt));
        $this->assertNull(LabExemption::refusal($oldExempt, 'docs-mcp', $keys));

        // New, with the new key: verifies.
        $new = CertificateSigner::fromSecretKey($newSecret)->sign($this->cert(['issued_at' => self::AFTER]));
        $this->assertSame($newId, $new['key_id']);
        $this->assertNull($keys->refusal($new));

        // New, with the OLD key, after the cutover: refused, labelled or not.
        $this->assertStringContainsString('retired', (string) $keys->refusal(CertificateSigner::fromSecretKey($oldSecret)->sign($this->cert(['issued_at' => self::AFTER]))));
        $this->assertStringContainsString('retired', (string) $keys->refusal($this->legacySign($this->cert(['issued_at' => self::AFTER]), $oldSecret)));

        // BACKDATED with the old key: refused too. This is the case a window alone misses.
        $backdated = $this->legacySign($this->cert(['commit' => str_repeat('d', 40)]), $oldSecret);
        $this->assertStringContainsString('not one the retired key', (string) $keys->refusal($backdated));
        $forgedExempt = $this->legacySign(LabExemption::record('fancy-forged', 'forged', false, str_repeat('c', 40), self::BEFORE), $oldSecret);
        $this->assertNotNull(LabExemption::refusal($forgedExempt, 'fancy-forged', $keys));

        // The new key before its window; an unknown key id; a key id that is not the signer's.
        $this->assertStringContainsString('before key', (string) $keys->refusal(CertificateSigner::fromSecretKey($newSecret)->sign($this->cert(['issued_at' => self::BEFORE]))));
        $unknown = $this->legacySign($this->cert(['key_id' => 'ed25519:0000000000000000', 'issued_at' => self::AFTER]), $newSecret);
        $this->assertStringContainsString('unknown key', (string) $keys->refusal($unknown));
        $claims = $this->legacySign($this->cert(['key_id' => $newId, 'issued_at' => self::AFTER]), $oldSecret);
        $this->assertStringContainsString('signature', (string) $keys->refusal($claims));
        $this->assertStringContainsString('issued_at', (string) $keys->refusal(CertificateSigner::fromSecretKey($newSecret)->sign($this->cert(['issued_at' => '2026-11-19 10:00']))));
    }

    public function test_a_second_rotation_keeps_the_first_key_frozen_and_retires_the_second(): void
    {
        [$aSecret, $aPublic] = $this->pair();
        [$bSecret, $bPublic] = $this->pair();
        [, $cPublic] = $this->pair();

        $aCert = $this->legacySign($this->cert(), $aSecret);
        $keys = LabKeys::forSingleKey($aPublic)->rotate($bPublic, self::T, [$aCert]);
        $bCert = CertificateSigner::fromSecretKey($bSecret)->sign($this->cert(['issued_at' => self::AFTER]));

        $keys = $keys->rotate($cPublic, '2026-12-01T00:00:00Z', [$aCert, $bCert]);
        $doc = $keys->document();

        $this->assertCount(3, $doc['keys']);
        $this->assertSame(self::T, $doc['keys'][0]['not_after'], 'An already-retired key keeps its own cutover.');
        $this->assertSame('2026-12-01T00:00:00Z', $doc['keys'][1]['not_after']);
        $this->assertNull($keys->refusal($aCert));
        $this->assertNull($keys->refusal($bCert));
        $this->assertNotNull($keys->refusal(CertificateSigner::fromSecretKey($bSecret)->sign($this->cert(['issued_at' => '2026-12-02T00:00:00Z']))));
    }

    public function test_a_key_list_that_does_not_hold_together_is_refused_whole(): void
    {
        [, $a] = $this->pair();
        [, $b] = $this->pair();
        $entry = static fn (string $public, array $over = []): array => $over + ['id' => LabKeys::keyId($public), 'public_key' => base64_encode($public), 'not_before' => null, 'not_after' => null];

        $bad = [
            'no keys' => ['v' => 1, 'keys' => []],
            'wrong version' => ['v' => 2, 'keys' => [$entry($a)]],
            'id is not its key\'s' => ['v' => 1, 'keys' => [$entry($a, ['id' => LabKeys::keyId($b)])]],
            'two unlabelled' => ['v' => 1, 'keys' => [$entry($a, ['unlabelled' => true]), $entry($b, ['unlabelled' => true])]],
            'bad digest' => ['v' => 1, 'keys' => [$entry($a, ['frozen_signatures' => ['zz']])]],
            'bad window' => ['v' => 1, 'keys' => [$entry($a, ['not_after' => 'tomorrow'])]],
            'listed twice' => ['v' => 1, 'keys' => [$entry($a), $entry($a)]],
        ];

        foreach ($bad as $what => $doc) {
            try {
                LabKeys::fromDocument($doc);
                $this->fail("Accepted a key list with {$what}.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('key list', $e->getMessage(), $what);
            }
        }
    }

    public function test_the_committed_key_list_loads_and_is_the_one_the_verifier_pins(): void
    {
        $keys = LabKeys::fromFile(base_path('lab-cert-keys.json'));
        $unlabelled = array_values(array_filter($keys->document()['keys'], static fn (array $k): bool => ($k['unlabelled'] ?? false) === true));

        // Every certificate issued before key ids names no key and must keep
        // resolving to the key that signed it.
        $this->assertCount(1, $unlabelled);
        $this->assertSame('P0VDlrWNo0M8iqUfCNyDbCerpxRC9bYU++BuZ40+6+0=', $unlabelled[0]['public_key']);

        $pinned = base_path('../../.ai/tools/lab-cert-keys.json');
        if (is_file($pinned)) {
            $this->assertEquals(json_decode((string) File::get($pinned), true), $keys->document(), 'The envelope verifier pins a different key list.');
        }
    }
}
