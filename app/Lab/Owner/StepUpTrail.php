<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use CBOR\Decoder;
use CBOR\StringStream;
use ChangeCouncil\Models\AuditEvent;
use ChangeCouncil\StepUp\OwnerAction;
use Cose\Key\Ec2Key;
use Cose\Key\Key;
use Cose\Key\OkpKey;
use Cose\Key\RsaKey;
use FancyPasskeys\Support\Base64Url;
use Throwable;

/**
 * Re-verifies a step-up from the audit log ALONE: no session, no database row
 * but the event, no call to the package that verified it at the time.
 *
 * For one piece of evidence (OwnerStepUps::finish) it checks that:
 *
 * 1. the challenge in clientDataJSON is sha256(canonical(bound)), so the
 *    signature covers exactly the action `bound.context` names;
 * 2. clientDataJSON is an assertion (`webauthn.get`) from the recorded origin;
 * 3. authenticatorData is for the recorded RP ID (its first 32 bytes are
 *    sha256(rp_id)) and has user presence;
 * 4. the signature over `authenticatorData || sha256(clientDataJSON)` verifies
 *    with the recorded COSE public key (ES256, RS256 or Ed25519);
 * 5. and, given the event, that the action it was recorded for is the one
 *    `bound.context` names.
 *
 * Decoding the COSE key uses the CBOR and COSE libraries web-auth/webauthn-lib
 * brings (approved with it); the signature check is PHP's openssl or sodium.
 */
final class StepUpTrail
{
    /** Audit event types that carry step-up evidence. */
    public const TYPES = ['owner.step_up', 'owner.passkey_enrolled', 'owner.passkey_revoked'];

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>|null  $expectedContext  the action the event was recorded for, when known
     * @return array{ok: bool, problems: list<string>}
     */
    public static function verify(array $evidence, ?array $expectedContext = null): array
    {
        $problems = [];
        try {
            $bound = (array) ($evidence['bound'] ?? []);
            $assertion = (array) ($evidence['assertion'] ?? []);
            $clientDataJson = Base64Url::decode((string) ($assertion['clientDataJSON'] ?? ''));
            $authData = Base64Url::decode((string) ($assertion['authenticatorData'] ?? ''));
            $signature = Base64Url::decode((string) ($assertion['signature'] ?? ''));
            $clientData = json_decode($clientDataJson, true);

            if (($bound['scheme'] ?? null) !== OwnerStepUps::SCHEME) {
                $problems[] = 'unknown scheme';
            }
            if (! is_array($clientData) || ($clientData['challenge'] ?? null) !== Base64Url::encode(OwnerStepUps::challengeFor($bound))) {
                $problems[] = 'the signed challenge is not sha256 of the recorded action';
            }
            if (($clientData['type'] ?? null) !== 'webauthn.get') {
                $problems[] = 'clientDataJSON is not an assertion';
            }
            if (($clientData['origin'] ?? null) !== ($evidence['origin'] ?? null)) {
                $problems[] = 'clientDataJSON was made at another origin than recorded';
            }
            if (strlen($authData) < 37 || ! hash_equals(hash('sha256', (string) ($evidence['rp_id'] ?? ''), true), substr($authData, 0, 32))) {
                $problems[] = 'authenticatorData is not for the recorded RP ID';
            } elseif ((ord($authData[32]) & 0x01) !== 0x01) {
                $problems[] = 'no user presence';
            }
            if ($expectedContext !== null) {
                // The event's own action, against what was signed. For a council
                // action the digest is RE-DERIVED from the signed context
                // (OwnerAction::digest), so the params are covered too.
                $signed = (array) ($bound['context'] ?? []);
                $council = (array) ($signed['council'] ?? []);
                $derived = isset($council['action']) ? (new OwnerAction((string) $council['action'], $council['ref'] ?? null, $council['address'] ?? null, (array) ($council['params'] ?? [])))->digest() : null;
                foreach ($expectedContext as $field => $value) {
                    $actual = $field === 'digest' ? $derived : ($council[$field] ?? $signed[$field] ?? null);
                    if ($actual !== $value) {
                        $problems[] = "the event records another {$field} than the one signed";
                    }
                }
            }
            if (! self::signatureVerifies((string) ($evidence['credential_public_key'] ?? ''), $authData.hash('sha256', $clientDataJson, true), $signature)) {
                $problems[] = 'the signature does not verify with the recorded public key';
            }
        } catch (Throwable $e) {
            $problems[] = 'unreadable evidence: '.$e->getMessage();
        }

        return ['ok' => $problems === [], 'problems' => $problems];
    }

    /**
     * Every step-up in the council audit log, newest first, each re-verified.
     *
     * @return list<array{seq:int, at:string, actor:string, type:string, action:?string, ref:?string, address:?string, credential_id:?string, user_verified:?bool, ok:bool, problems:list<string>}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (AuditEvent::query()->whereIn('type', self::TYPES)->orderByDesc('seq')->get() as $event) {
            $data = (array) $event->data;
            $evidence = $data['evidence'] ?? ($data['step_up'] ?? null);
            if (! is_array($evidence)) {
                // A break-glass enrolment carries no assertion: there was no passkey to make one with.
                $rows[] = ['seq' => (int) $event->seq, 'at' => (string) $event->at, 'actor' => (string) $event->actor, 'type' => (string) $event->type,
                    'action' => $data['action'] ?? null, 'ref' => $data['ref'] ?? null, 'address' => $data['address'] ?? null,
                    'credential_id' => $data['credential_id'] ?? null, 'user_verified' => null, 'break_glass' => (bool) ($data['break_glass'] ?? false),
                    'ok' => (bool) ($data['break_glass'] ?? false), 'problems' => ($data['break_glass'] ?? false) ? [] : ['no evidence recorded']];

                continue;
            }
            $expected = $event->type === 'owner.step_up'
                ? ['action' => $data['action'] ?? null, 'ref' => $data['ref'] ?? null, 'address' => $data['address'] ?? null, 'digest' => $data['digest'] ?? null]
                : ['action' => $data['action'] ?? null];
            $check = self::verify($evidence, $expected);
            $rows[] = ['seq' => (int) $event->seq, 'at' => (string) $event->at, 'actor' => (string) $event->actor, 'type' => (string) $event->type,
                'action' => $data['action'] ?? ($evidence['bound']['context']['action'] ?? null), 'ref' => $data['ref'] ?? null, 'address' => $data['address'] ?? null,
                'credential_id' => $evidence['credential_id'] ?? null, 'user_verified' => $evidence['user_verified'] ?? null, 'break_glass' => false,
                'ok' => $check['ok'], 'problems' => $check['problems']];
        }

        return $rows;
    }

    private static function signatureVerifies(string $coseB64, string $data, string $signature): bool
    {
        $map = Decoder::create()->decode(StringStream::create(Base64Url::decode($coseB64)))->normalize();
        $key = Key::createFromData((array) $map);

        return match (true) {
            $key instanceof Ec2Key => openssl_verify($data, $signature, $key->asPEM(), OPENSSL_ALGO_SHA256) === 1,
            $key instanceof RsaKey => openssl_verify($data, $signature, $key->asPem(), OPENSSL_ALGO_SHA256) === 1,
            $key instanceof OkpKey => sodium_crypto_sign_verify_detached($signature, $data, $key->x()),
            default => false,
        };
    }
}
