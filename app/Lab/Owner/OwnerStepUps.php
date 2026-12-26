<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use App\Models\User;
use ChangeCouncil\StepUp\StepUpRefused;
use ChangeCouncil\Support\CanonicalJson;
use Composer\InstalledVersions;
use FancyPasskeys\PasskeyException;
use FancyPasskeys\Support\Base64Url;
use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;

/**
 * The owner's passkey step-up: a fresh assertion, bound to ONE action, for
 * every owner action the lab gates (Change Council owner actions through
 * PasskeyStepUp, and the lab's own passkey management).
 *
 * ## How an assertion is bound to an action
 *
 * `begin()` writes down what is being confirmed:
 *
 *     bound = {scheme, context, actor, nonce (32 CSPRNG bytes), issued_at}
 *
 * and the WebAuthn challenge is `sha256(canonical(bound))`
 * (ChangeCouncil\Support\CanonicalJson, the council's own canonical form). The
 * authenticator signs `authenticatorData || sha256(clientDataJSON)`, and
 * clientDataJSON carries that challenge, so the signature covers the action:
 * an assertion made for "approve CC-fancy-0003" is, cryptographically, not one
 * for "revoke CC-fancy-0004" or "set weight 5". The nonce keeps the challenge
 * unpredictable. Single use comes twice: our record is pulled from the cache,
 * and fancy-passkeys pulls its own challenge before verifying.
 *
 * `finish()` checks the presented context against the recorded one BEFORE any
 * verification (a reused assertion for another action is `action_mismatch`),
 * verifies through fancy-passkeys, checks the user, and re-derives the
 * challenge from `bound` and compares it with the one in clientDataJSON.
 *
 * The evidence it returns is everything StepUpTrail needs to re-verify the
 * signature offline, later, from the audit log alone: the assertion, the
 * credential's public key and `bound`. All public data; no secret.
 */
final class OwnerStepUps
{
    public const SCHEME = 'flabs-owner-step-up/v1';

    public const ENROL_URL = '/owner/passkeys';

    public function __construct(private readonly PasskeyCeremonies $ceremonies, private readonly Cache $cache, private readonly int $ttl = 300) {}

    public function hasPasskeys(User $owner): bool
    {
        return $this->ceremonies->credentials($this->handle($owner)) !== [];
    }

    /**
     * The challenge for the client: a passkey assertion bound to $context, or,
     * when the owner has no passkey yet, where to enrol one.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function begin(User $owner, array $context): array
    {
        if (! $this->hasPasskeys($owner)) {
            return ['method' => 'enrol-first', 'enrol_url' => self::ENROL_URL,
                'message' => 'Owner actions need a passkey. Enrol one first (the first enrolment is the audited break-glass).'];
        }

        $bound = [
            'scheme' => self::SCHEME,
            'context' => $context,
            'actor' => (string) $owner->email,
            'nonce' => Base64Url::encode(random_bytes(32)),
            'issued_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
        $issued = $this->ceremonies->startAssertion($this->handle($owner), self::challengeFor($bound));
        $this->cache->put(self::key($issued['state']), ['bound' => $bound, 'user_id' => $owner->getKey()], $this->ttl);

        return ['method' => 'passkey', 'state' => $issued['state'], 'publicKey' => $issued['publicKey'], 'context' => $context];
    }

    /**
     * Verify a proof for exactly $context. Returns the evidence to record.
     *
     * @param  array<string, mixed>  $context
     * @param  array<mixed>  $proof  {state, response: AuthenticationResponseJSON}
     * @return array<string, mixed>
     *
     * @throws StepUpRefused
     */
    public function finish(User $owner, array $context, array $proof): array
    {
        $state = $proof['state'] ?? null;
        $response = $proof['response'] ?? null;
        if (! is_string($state) || $state === '' || strlen($state) > 512 || ! is_array($response)) {
            throw new StepUpRefused('invalid_proof');
        }

        $record = $this->cache->pull(self::key($state));
        if (! is_array($record) || ! is_array($record['bound'] ?? null)) {
            throw new StepUpRefused('challenge_not_found');
        }
        $bound = $record['bound'];
        if ((string) ($record['user_id'] ?? '') !== (string) $owner->getKey()) {
            throw new StepUpRefused('wrong_owner');
        }
        // Before any verification: an assertion made for one action is never
        // even checked against another.
        if (CanonicalJson::encode($bound['context']) !== CanonicalJson::encode($context)) {
            throw new StepUpRefused('action_mismatch', [
                'confirmed' => 'sha256:'.hash('sha256', CanonicalJson::encode($bound['context'])),
                'attempted' => 'sha256:'.hash('sha256', CanonicalJson::encode($context)),
            ]);
        }

        try {
            $done = $this->ceremonies->finishAssertion($state, $response);
        } catch (PasskeyException $e) {
            // The precise code is safe here: the caller is the authenticated
            // owner, and the audit log is the place clone detection should show.
            throw new StepUpRefused('passkey_'.$e->errorCode->value);
        } catch (Throwable) {
            throw new StepUpRefused('passkey_invalid_response');
        }
        if (! hash_equals($this->handle($owner), $done['userHandle'])) {
            throw new StepUpRefused('wrong_owner');
        }

        $clientDataJson = Base64Url::decode((string) ($response['response']['clientDataJSON'] ?? ''));
        $clientData = json_decode($clientDataJson, true);
        $challenge = Base64Url::encode(self::challengeFor($bound));
        if (! is_array($clientData) || ($clientData['challenge'] ?? null) !== $challenge) {
            throw new StepUpRefused('binding_mismatch');
        }
        $authData = Base64Url::decode((string) ($response['response']['authenticatorData'] ?? ''));
        $flags = strlen($authData) > 32 ? ord($authData[32]) : 0;
        $credential = $done['credential'];

        return [
            'method' => 'passkey',
            'scheme' => self::SCHEME,
            'rp_id' => $this->ceremonies->rpId(),
            'origin' => is_string($clientData['origin'] ?? null) ? $clientData['origin'] : null,
            'credential_id' => $credential->id,
            // COSE, base64url: public, and what the signature verifies against.
            'credential_public_key' => $credential->publicKey,
            'sign_count' => $credential->signCount,
            'user_present' => ($flags & 0x01) === 0x01,
            'user_verified' => ($flags & 0x04) === 0x04,
            'challenge' => $challenge,
            'bound' => $bound,
            'assertion' => [
                'clientDataJSON' => (string) $response['response']['clientDataJSON'],
                'authenticatorData' => (string) $response['response']['authenticatorData'],
                'signature' => (string) ($response['response']['signature'] ?? ''),
                'userHandle' => is_string($response['response']['userHandle'] ?? null) ? $response['response']['userHandle'] : null,
            ],
            'verified_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'verified_by' => 'particle-academy/fancy-passkeys '.self::version('particle-academy/fancy-passkeys').' (web-auth/webauthn-lib '.self::version('web-auth/webauthn-lib').')',
        ];
    }

    /** The WebAuthn challenge for a bound action: sha256 of its canonical form. */
    public static function challengeFor(array $bound): string
    {
        return hash('sha256', CanonicalJson::encode($bound), true);
    }

    private function handle(User $owner): string
    {
        return $owner->passkeyUserHandle();
    }

    private static function key(string $state): string
    {
        return 'owner-step-up:'.hash('sha256', $state);
    }

    private static function version(string $package): string
    {
        try {
            return (string) InstalledVersions::getPrettyVersion($package);
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
