<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * Ed25519 over canonical JSON, with PHP's built-in sodium. No third-party code.
 *
 * ## Canonical form
 *
 * Object keys sorted at every depth, lists kept in order, no whitespace, and
 * strings escaped the way JavaScript's `JSON.stringify` escapes them: slashes,
 * non-ASCII and U+2028/U+2029 left as they are. The Node verifier rebuilds the
 * same bytes from the parsed file, so the file itself can be pretty-printed and
 * reformatted without breaking the signature, while any change to a VALUE does.
 *
 * ## Detached
 *
 * The signature is the `signature` field, base64, and it signs every other
 * field. A verifier removes that one field and canonicalises the rest.
 *
 * ## Key id
 *
 * Every record it signs carries `key_id`, so a verifier picks the right key
 * from the lab's key list (LabKeys, `lab-cert-keys.json`). `verify()` checks
 * the signature against ONE raw key; whether that key was valid for the record
 * is LabKeys::refusal(), which every reader of published records goes through.
 */
final class CertificateSigner
{
    public const SIGNATURE_FIELD = 'signature';

    private function __construct(private readonly string $secretKey) {}

    /** A signer over a raw 64-byte Ed25519 secret key. */
    public static function fromSecretKey(string $secretKey): self
    {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Not an Ed25519 secret key.');
        }

        return new self($secretKey);
    }

    /** The key `lab:certify-keygen` wrote to the lab's `.env`. */
    public static function fromConfig(): self
    {
        $encoded = (string) config('lab.certify.secret_key', '');

        if ($encoded === '') {
            throw new RuntimeException('LAB_CERT_SECRET_KEY is not set in the lab\'s .env. Run `php artisan lab:certify-keygen` once; a certificate is never issued unsigned.');
        }

        $key = base64_decode($encoded, true);

        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('LAB_CERT_SECRET_KEY is not a base64 Ed25519 secret key. Rotate it with `php artisan lab:certify-keygen --force`.');
        }

        return new self($key);
    }

    /** This signer's key id (LabKeys::keyId), derived from its own secret. */
    public function keyId(): string
    {
        return LabKeys::keyId(sodium_crypto_sign_publickey_from_secretkey($this->secretKey));
    }

    /**
     * Signs the record with `key_id` set to this signer's key, inside the signed
     * body, so a verifier knows which key in the list to check it against.
     *
     * @param  array<string,mixed>  $certificate
     * @return array<string,mixed> the certificate with its key id and detached signature
     */
    public function sign(array $certificate): array
    {
        unset($certificate[self::SIGNATURE_FIELD]);
        $certificate['key_id'] = $this->keyId();

        return $certificate + [
            self::SIGNATURE_FIELD => base64_encode(sodium_crypto_sign_detached(self::canonical($certificate), $this->secretKey)),
        ];
    }

    /** @param array<string,mixed> $signed */
    public static function verify(array $signed, string $publicKey): bool
    {
        $signature = base64_decode((string) ($signed[self::SIGNATURE_FIELD] ?? ''), true);

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        unset($signed[self::SIGNATURE_FIELD]);

        return sodium_crypto_sign_verify_detached($signature, self::canonical($signed), $publicKey);
    }

    public static function canonical(mixed $value): string
    {
        return json_encode(
            self::sorted($value),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR,
        );
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            if (is_float($value)) {
                // PHP and JavaScript print floats differently. Nothing in a
                // certificate is fractional; refusing one keeps it that way.
                throw new RuntimeException('A certificate carries integers only, never floats.');
            }

            return $value;
        }

        if (array_is_list($value)) {
            return array_map(self::sorted(...), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(self::sorted(...), $value);
    }
}
