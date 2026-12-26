<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Owner\PasskeyCeremonies;
use FancyPasskeys\PasskeyException;
use FancyPasskeys\PasskeyUser;
use FancyPasskeys\StoredCredential;
use FancyPasskeys\Support\Base64Url;
use RuntimeException;

/**
 * PasskeyCeremonies for the suite, with a software authenticator that makes
 * REAL ES256 signatures (openssl), so StepUpTrail's offline check runs on real
 * cryptography. What the fake does not do is web-auth's verification: it
 * checks the state, the challenge and that the credential is known, which is
 * what OwnerStepUps relies on. The real ceremony is the browser test's
 * (tests/browser/council-step-up.mjs).
 */
final class FakePasskeyCeremonies implements PasskeyCeremonies
{
    public const RP_ID = 'flabs.test';

    public const ORIGIN = 'https://flabs.test';

    /** @var array<string, array{challenge: string, handle: string}> issued assertions, by state */
    public array $assertions = [];

    /** @var array<string, string> issued enrolments: state => user handle */
    public array $enrolments = [];

    /** @var array<string, StoredCredential> */
    public array $credentials = [];

    /** @var array<string, \OpenSSLAsymmetricKey> private keys, by credential id */
    private array $keys = [];

    private int $counter = 0;

    public function startAssertion(string $userHandle, string $challenge): array
    {
        $state = 'st-'.bin2hex(random_bytes(8));
        $this->assertions[$state] = ['challenge' => $challenge, 'handle' => $userHandle];

        return ['state' => $state, 'publicKey' => ['challenge' => Base64Url::encode($challenge), 'rpId' => self::RP_ID,
            'allowCredentials' => array_values(array_map(static fn (StoredCredential $c): array => ['type' => 'public-key', 'id' => $c->id], $this->credentials($userHandle)))]];
    }

    public function finishAssertion(string $state, array $response): array
    {
        $issued = $this->assertions[$state] ?? throw PasskeyException::challengeNotFound();
        unset($this->assertions[$state]);
        $clientData = json_decode(Base64Url::decode((string) ($response['response']['clientDataJSON'] ?? '')), true);
        if (($clientData['challenge'] ?? null) !== Base64Url::encode($issued['challenge'])) {
            throw PasskeyException::verificationFailed();
        }
        $credential = $this->credentials[(string) ($response['id'] ?? '')] ?? throw PasskeyException::unknownCredential();
        $credential = $this->credentials[$credential->id] = $credential->with(signCount: $credential->signCount + 1);

        return ['userHandle' => $credential->userHandle, 'credential' => $credential];
    }

    public function startEnrolment(PasskeyUser $user): array
    {
        $state = 'en-'.bin2hex(random_bytes(8));
        $this->enrolments[$state] = $user->handle;

        return ['state' => $state, 'publicKey' => ['challenge' => Base64Url::encode(random_bytes(32)), 'rp' => ['id' => self::RP_ID], 'user' => ['id' => $user->handle]]];
    }

    public function finishEnrolment(string $state, array $response, ?string $name): StoredCredential
    {
        $handle = $this->enrolments[$state] ?? throw PasskeyException::challengeNotFound();
        unset($this->enrolments[$state]);
        $id = (string) ($response['id'] ?? throw PasskeyException::invalidResponse());
        $key = $this->keys[$id] ?? throw new RuntimeException('Enrol with a key from authenticator() first.');

        return $this->credentials[$id] = new StoredCredential($id, self::cosePublicKey($key), $handle, 0, ['internal'], null, false, false, true, 'none', $name, now()->toIso8601String());
    }

    public function credentials(string $userHandle): array
    {
        return array_values(array_filter($this->credentials, static fn (StoredCredential $c): bool => $c->userHandle === $userHandle));
    }

    public function find(string $credentialId): ?StoredCredential
    {
        return $this->credentials[$credentialId] ?? null;
    }

    public function delete(string $credentialId): void
    {
        unset($this->credentials[$credentialId]);
    }

    public function rpId(): string
    {
        return self::RP_ID;
    }

    // ------------------------------------------------- the software authenticator

    /** A new P-256 key; returns the registration response that enrols it. */
    public function newKey(): array
    {
        $id = Base64Url::encode(random_bytes(16));
        // An explicit (empty) config: on Windows PHP finds no openssl.cnf of its own.
        $config = tempnam(sys_get_temp_dir(), 'flabs-ossl');
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]);
        @unlink($config);
        $this->keys[$id] = $key ?: throw new RuntimeException('openssl could not make a key: '.openssl_error_string());

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => ['clientDataJSON' => '', 'attestationObject' => '']];
    }

    /**
     * Sign a step-up challenge (the `step_up` of a 428) as the authenticator
     * would: a real ES256 signature over authenticatorData || sha256(clientDataJSON).
     *
     * @param  array<string, mixed>  $challenge
     * @return array{state: string, response: array<string, mixed>}
     */
    public function sign(array $challenge, string $credentialId, string $origin = self::ORIGIN, int $flags = 0x05): array
    {
        $clientDataJson = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge['publicKey']['challenge'], 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        $authData = hash('sha256', self::RP_ID, true).chr($flags).pack('N', ++$this->counter);
        openssl_sign($authData.hash('sha256', (string) $clientDataJson, true), $signature, $this->keys[$credentialId], OPENSSL_ALGO_SHA256);
        $handle = $this->credentials[$credentialId]->userHandle ?? null;

        return ['state' => (string) $challenge['state'], 'response' => ['id' => $credentialId, 'rawId' => $credentialId, 'type' => 'public-key', 'response' => [
            'clientDataJSON' => Base64Url::encode((string) $clientDataJson),
            'authenticatorData' => Base64Url::encode($authData),
            'signature' => Base64Url::encode((string) $signature),
            'userHandle' => $handle === null ? null : $handle,
        ]]];
    }

    /** The COSE_Key (EC2, ES256) of a P-256 key, base64url, CBOR written out by hand. */
    private static function cosePublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];
        $x = str_pad($ec['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        // {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cbor = "\xA5"."\x01\x02"."\x03\x26"."\x20\x01"."\x21\x58\x20".$x."\x22\x58\x20".$y;

        return Base64Url::encode($cbor);
    }
}
