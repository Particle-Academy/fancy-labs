<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabKeys;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/**
 * `lab:certify-keygen`: the secret key goes ONLY into the lab's `.env`, never
 * printed and never committed; the public key goes into the committed key list
 * `lab-cert-keys.json`. Run again with --force it ROTATES: the old key is
 * retired with the signatures it already made frozen in, so every published
 * certificate keeps verifying and nothing new can be signed with it
 * (.ai/plans/lab-cert-key-rotation.md).
 */
final class LabCertifyKeygenTest extends TestCase
{
    private string $dir;

    private string $keys;

    private ?LabCertificateRemote $remote = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/keygen-'.bin2hex(random_bytes(4)));
        $this->keys = $this->dir.'/lab-cert-keys.json';
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/.env', "APP_NAME=flabs\nLAB_CERT_SECRET_KEY=\n");

        // Never the lab's real .env, key list or certificates.
        $this->app->useEnvironmentPath($this->dir);
        config(['lab.certify.keys_path' => $this->keys, 'lab.certify.path' => $this->dir.'/no-clone']);
    }

    protected function tearDown(): void
    {
        $this->remote?->remove();
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    private function envSecret(): string
    {
        $this->assertSame(1, preg_match('/^LAB_CERT_SECRET_KEY=(\S+)$/m', (string) file_get_contents($this->dir.'/.env'), $m));

        return $m[1];
    }

    public function test_it_writes_the_secret_to_env_and_the_public_key_to_the_key_list_and_prints_no_secret(): void
    {
        $exit = Artisan::call('lab:certify-keygen');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);

        $env = (string) file_get_contents($this->dir.'/.env');
        $this->assertStringContainsString("APP_NAME=flabs\n", $env, 'The rest of .env is kept.');
        $this->assertSame(1, substr_count($env, 'LAB_CERT_SECRET_KEY='), 'Replaced in place, not appended twice.');

        $encoded = $this->envSecret();
        $secret = base64_decode($encoded, true);
        $this->assertSame(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, strlen((string) $secret));
        $this->assertStringNotContainsString($encoded, $output, 'The secret key must never be printed.');

        $public = sodium_crypto_sign_publickey_from_secretkey((string) $secret);
        $doc = LabKeys::fromFile($this->keys)->document();
        $this->assertCount(1, $doc['keys']);
        $this->assertSame(base64_encode($public), $doc['keys'][0]['public_key']);
        $this->assertSame(LabKeys::keyId($public), $doc['keys'][0]['id']);
        $this->assertStringContainsString(LabKeys::keyId($public), $output, 'The new key id is printed.');

        // The pair works end to end through the signer and the key list.
        config(['lab.certify.secret_key' => $encoded]);
        $signed = CertificateSigner::fromConfig()->sign(['v' => 1, 'package' => 'holy-sheet', 'issued_at' => gmdate('Y-m-d\TH:i:s\Z')]);
        $this->assertNull(LabKeys::fromFile($this->keys)->refusal($signed));
    }

    public function test_it_refuses_to_replace_an_existing_key_without_force(): void
    {
        File::put($this->dir.'/.env', "LAB_CERT_SECRET_KEY=already-here\n");

        $exit = Artisan::call('lab:certify-keygen');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--force', Artisan::output());
        $this->assertSame("LAB_CERT_SECRET_KEY=already-here\n", file_get_contents($this->dir.'/.env'));
        $this->assertFileDoesNotExist($this->keys);
    }

    public function test_it_appends_the_key_when_env_has_no_line_for_it(): void
    {
        File::put($this->dir.'/.env', 'APP_NAME=flabs');

        $this->assertSame(0, Artisan::call('lab:certify-keygen'));
        $this->assertMatchesRegularExpression('/^APP_NAME=flabs\nLAB_CERT_SECRET_KEY=\S+\n$/', (string) file_get_contents($this->dir.'/.env'));
    }

    public function test_force_rotates_the_key_and_every_published_record_still_verifies(): void
    {
        // The lab as it was: one key, and certificates it published.
        $this->remote = new LabCertificateRemote($this->dir.'/remote');
        $this->assertSame(0, Artisan::call('lab:certify-keygen'));
        $oldEncoded = $this->envSecret();
        $oldSecret = (string) base64_decode($oldEncoded, true);
        $old = CertificateSigner::fromSecretKey($oldSecret);
        $published = $old->sign(['v' => 1, 'package' => 'holy-sheet', 'version' => '2.11.0', 'issued_at' => '2026-11-12T10:00:00Z']);
        $this->remote->pushFile('holy-sheet/2.11.0.json', (string) json_encode($published));

        $exit = Artisan::call('lab:certify-keygen', ['--force' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);

        $newEncoded = $this->envSecret();
        $this->assertNotSame($oldEncoded, $newEncoded);
        $this->assertStringNotContainsString($oldEncoded, (string) file_get_contents($this->dir.'/.env'), 'The old secret leaves .env.');
        $this->assertStringNotContainsString($oldEncoded, $output);
        $this->assertStringNotContainsString($newEncoded, $output);

        $keys = LabKeys::fromFile($this->keys);
        $doc = $keys->document();
        $this->assertCount(2, $doc['keys']);
        $this->assertNotNull($doc['keys'][0]['not_after']);
        $this->assertCount(1, $doc['keys'][0]['frozen_signatures']);
        $this->assertSame($doc['keys'][0]['not_after'], $doc['keys'][1]['not_before']);
        $this->assertStringContainsString('1 published record', $output);

        // Published before: still verifies.
        $this->assertNull($keys->refusal($published));
        // Signed with the old key now, dated now or backdated: refused.
        $this->assertNotNull($keys->refusal($old->sign(['v' => 1, 'package' => 'holy-sheet', 'version' => '2.12.0', 'issued_at' => gmdate('Y-m-d\TH:i:s\Z')])));
        $this->assertNotNull($keys->refusal($old->sign(['v' => 1, 'package' => 'holy-sheet', 'version' => '2.12.0', 'issued_at' => '2026-11-12T10:00:00Z'])));
        // Signed with the new key: verifies.
        $new = CertificateSigner::fromSecretKey((string) base64_decode($newEncoded, true));
        $this->assertNull($keys->refusal($new->sign(['v' => 1, 'package' => 'holy-sheet', 'version' => '2.12.0', 'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 2)])));
    }

    public function test_rotation_refuses_when_it_cannot_see_what_the_old_key_published(): void
    {
        // A key list with an active key, and no certificates clone to freeze
        // from: rotating would freeze nothing and every published certificate
        // would stop verifying. Nothing is written.
        $this->assertSame(0, Artisan::call('lab:certify-keygen'));
        $before = (string) file_get_contents($this->dir.'/.env');
        $list = (string) file_get_contents($this->keys);
        config(['lab.certify.remote' => $this->dir.'/no-such-remote.git']);

        $this->assertSame(1, Artisan::call('lab:certify-keygen', ['--force' => true]));
        $this->assertSame($before, file_get_contents($this->dir.'/.env'));
        $this->assertSame($list, file_get_contents($this->keys));
    }

    public function test_the_secret_key_is_ignored_by_git_and_the_key_list_is_not(): void
    {
        $ignore = (string) file_get_contents(base_path('.gitignore'));

        $this->assertMatchesRegularExpression('/^\.env$/m', $ignore);
        $this->assertDoesNotMatchRegularExpression('/lab-cert-keys/', $ignore);
        $this->assertMatchesRegularExpression('#^/storage/lab-certificates$#m', $ignore);
        $this->assertFileDoesNotExist(base_path('public-key.ed25519'), 'The single public key file was replaced by lab-cert-keys.json.');
    }
}
