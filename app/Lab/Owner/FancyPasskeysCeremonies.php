<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use FancyPasskeys\Contracts\ChallengeStore;
use FancyPasskeys\Contracts\CredentialStore;
use FancyPasskeys\PasskeyPolicy;
use FancyPasskeys\PasskeyServer;
use FancyPasskeys\PasskeyUser;
use FancyPasskeys\RelyingParty;
use FancyPasskeys\StoredCredential;
use FancyPasskeys\Support\Base64Url;
use RuntimeException;

/**
 * PasskeyCeremonies over particle-academy/fancy-passkeys, with the package's
 * own relying party, policy, challenge store and credential store. No
 * cryptography here: web-auth/webauthn-lib, through the package, verifies.
 *
 * ## The action-bound challenge
 *
 * PasskeyServer draws its challenge from its injectable `$randomBytes` (32
 * bytes, then 32 for the opaque state). For a step-up the FIRST draw is the
 * caller's action-derived challenge instead; every other draw is the CSPRNG.
 * That relies on an order the package does not promise, so it is CHECKED: the
 * issued options must carry exactly that challenge, or the step-up refuses to
 * start (fails closed) rather than issuing an assertion that covers nothing.
 */
final class FancyPasskeysCeremonies implements PasskeyCeremonies
{
    public function __construct(
        private readonly RelyingParty $rp,
        private readonly PasskeyPolicy $policy,
        private readonly ChallengeStore $challenges,
        private readonly CredentialStore $store,
    ) {}

    public function startAssertion(string $userHandle, string $challenge): array
    {
        if (strlen($challenge) !== 32) {
            throw new RuntimeException('A step-up challenge is 32 bytes.');
        }
        $pending = [$challenge];
        $server = new PasskeyServer($this->rp, $this->policy, $this->challenges, $this->store, null,
            static function (int $length) use (&$pending): string {
                $next = array_shift($pending);

                return $next !== null && strlen($next) === $length ? $next : random_bytes($length);
            });
        $issued = $server->startAuthentication($userHandle);

        if (($issued['publicKey']['challenge'] ?? null) !== Base64Url::encode($challenge)) {
            throw new RuntimeException('fancy-passkeys did not issue the action-bound challenge; the step-up refuses to start rather than sign something unbound.');
        }

        return $issued;
    }

    public function finishAssertion(string $state, array $response): array
    {
        $done = $this->server()->finishAuthentication($state, $response);

        return ['userHandle' => $done['userHandle'], 'credential' => $done['credential']];
    }

    public function startEnrolment(PasskeyUser $user): array
    {
        return $this->server()->startRegistration($user);
    }

    public function finishEnrolment(string $state, array $response, ?string $name): StoredCredential
    {
        return $this->server()->finishRegistration($state, $response, $name)['credential'];
    }

    public function credentials(string $userHandle): array
    {
        return array_values($this->store->findByUserHandle($userHandle));
    }

    public function find(string $credentialId): ?StoredCredential
    {
        return $this->store->findById($credentialId);
    }

    public function delete(string $credentialId): void
    {
        $this->store->delete($credentialId);
    }

    public function rpId(): string
    {
        return $this->rp->id;
    }

    private function server(): PasskeyServer
    {
        return new PasskeyServer($this->rp, $this->policy, $this->challenges, $this->store);
    }
}
