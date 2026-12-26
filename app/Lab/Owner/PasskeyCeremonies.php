<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use FancyPasskeys\PasskeyException;
use FancyPasskeys\PasskeyUser;
use FancyPasskeys\StoredCredential;

/**
 * The owner step-up's view of particle-academy/fancy-passkeys: the two
 * ceremonies and the credential store. The real one is FancyPasskeysCeremonies;
 * the unit tests bind a fake, and the browser test drives the real one with a
 * virtual authenticator.
 */
interface PasskeyCeremonies
{
    /**
     * Issue assertion options for this user's passkeys whose challenge is
     * EXACTLY $challenge (32 bytes the caller derived from the action), so the
     * signature covers the action itself.
     *
     * @return array{state: string, publicKey: array<string, mixed>}
     */
    public function startAssertion(string $userHandle, string $challenge): array;

    /**
     * @param  array<string, mixed>  $response  AuthenticationResponseJSON
     * @return array{userHandle: string, credential: StoredCredential}
     *
     * @throws PasskeyException
     */
    public function finishAssertion(string $state, array $response): array;

    /** @return array{state: string, publicKey: array<string, mixed>} */
    public function startEnrolment(PasskeyUser $user): array;

    /**
     * @param  array<string, mixed>  $response  RegistrationResponseJSON
     *
     * @throws PasskeyException
     */
    public function finishEnrolment(string $state, array $response, ?string $name): StoredCredential;

    /** @return list<StoredCredential> */
    public function credentials(string $userHandle): array;

    public function find(string $credentialId): ?StoredCredential;

    public function delete(string $credentialId): void;

    /** The relying party ID the ceremonies are bound to. */
    public function rpId(): string;
}
