<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * The lab's certificate key LIST, `lab-cert-keys.json`: every public key that
 * has ever signed for the lab, each with the window it was valid in.
 *
 *     {"v":1,"keys":[{"id","public_key","not_before","not_after",
 *                     "unlabelled"?, "frozen_signatures"?}, ...]}
 *
 * A record names its key with `key_id`, inside the signed body. A record with
 * none (everything issued before key ids, 2026-11-18) resolves to the one key
 * marked `unlabelled`. A key verifies a record only when the signature verifies
 * against it, `issued_at` lies in its window, and, for a RETIRED key (one with
 * `frozen_signatures`), the signature is one it had already made when it was
 * retired. That last rule is what stops a leaked key: `issued_at` is written by
 * whoever holds the key, so a window alone would let it backdate.
 *
 * The same rules as `.ai/tools/verify-lab-cert.mjs`, the release gates'
 * verifier, which pins a copy of this file. Rotation:
 * .ai/plans/lab-cert-key-rotation.md (`lab:certify-keygen --force`).
 */
final class LabKeys
{
    public const FILE = 'lab-cert-keys.json';

    private const KEY_ID = '/^ed25519:[0-9a-f]{16}$/';

    private const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    private const DIGEST = '/^[0-9a-f]{64}$/';

    /** @param list<array<string,mixed>> $keys validated entries */
    private function __construct(private readonly array $keys) {}

    /** `ed25519:` + 16 hex of sha256 over the raw 32-byte public key. */
    public static function keyId(string $rawPublicKey): string
    {
        return 'ed25519:'.substr(hash('sha256', $rawPublicKey), 0, 16);
    }

    /** A list of one key, open-ended and unlabelled: for tests and a first key. */
    public static function forSingleKey(string $rawPublicKey): self
    {
        return self::fromDocument(['v' => 1, 'keys' => [self::entry($rawPublicKey, null, null) + ['unlabelled' => true]]]);
    }

    public static function fromConfig(): self
    {
        return self::fromFile((string) config('lab.certify.keys_path'));
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("The lab's key list is missing at {$path}.");
        }

        $doc = json_decode((string) file_get_contents($path), true);
        if (! is_array($doc)) {
            throw new RuntimeException("The lab's key list at {$path} is not JSON.");
        }

        return self::fromDocument($doc);
    }

    /**
     * Every entry is checked; any flaw refuses the whole list. A list that is
     * half-read is a list whose other half is silently trusted.
     *
     * @param  array<mixed>  $doc
     */
    public static function fromDocument(array $doc): self
    {
        $bad = static fn (string $why): RuntimeException => new RuntimeException("The lab's key list is invalid: {$why}.");

        if (($doc['v'] ?? null) !== 1 || ! is_array($doc['keys'] ?? null) || $doc['keys'] === [] || ! array_is_list($doc['keys'])) {
            throw $bad('it needs v:1 and a non-empty keys list');
        }

        $keys = [];
        $seen = [];
        $unlabelled = 0;
        foreach ($doc['keys'] as $i => $k) {
            if (! is_array($k)) {
                throw $bad("key {$i} is not an object");
            }
            $raw = is_string($k['public_key'] ?? null) ? base64_decode($k['public_key'], true) : false;
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($raw) !== $k['public_key']) {
                throw $bad("key {$i} has no base64 Ed25519 public_key");
            }
            if (! is_string($k['id'] ?? null) || preg_match(self::KEY_ID, $k['id']) !== 1 || $k['id'] !== self::keyId($raw)) {
                throw $bad("key {$i}'s id is not its public key's (".self::keyId($raw).')');
            }
            if (isset($seen[$k['id']])) {
                throw $bad("key {$k['id']} is listed twice");
            }
            $seen[$k['id']] = true;
            foreach (['not_before', 'not_after'] as $edge) {
                $v = $k[$edge] ?? null;
                if ($v !== null && (! is_string($v) || preg_match(self::INSTANT, $v) !== 1)) {
                    throw $bad("key {$k['id']} {$edge} is not null or YYYY-MM-DDTHH:MM:SSZ");
                }
            }
            if (array_key_exists('unlabelled', $k) && ! is_bool($k['unlabelled'])) {
                throw $bad("key {$k['id']} unlabelled is not a boolean");
            }
            if (array_key_exists('frozen_signatures', $k)) {
                $f = $k['frozen_signatures'];
                if (! is_array($f) || ! array_is_list($f) || array_filter($f, static fn ($d): bool => ! is_string($d) || preg_match(self::DIGEST, $d) !== 1) !== []) {
                    throw $bad("key {$k['id']} frozen_signatures is not a list of sha256 hex digests");
                }
            }
            $unlabelled += ($k['unlabelled'] ?? false) === true ? 1 : 0;

            $keys[] = ['raw' => $raw] + $k + ['not_before' => null, 'not_after' => null];
        }

        if ($unlabelled > 1) {
            throw $bad('more than one key is unlabelled');
        }

        return new self($keys);
    }

    /**
     * Why $signed does NOT verify, or null when it does.
     *
     * @param  array<string,mixed>  $signed
     */
    public function refusal(array $signed): ?string
    {
        if (array_key_exists('key_id', $signed)) {
            $key = $this->find($signed['key_id']);
            if ($key === null) {
                return 'it names an unknown key '.json_encode($signed['key_id']);
            }
        } else {
            $key = $this->unlabelled();
            if ($key === null) {
                return 'it names no key_id and no key is unlabelled';
            }
        }

        if (! CertificateSigner::verify($signed, $key['raw'])) {
            return "the signature does not verify against the lab key {$key['id']}";
        }

        $at = $signed['issued_at'] ?? null;
        if (! is_string($at) || preg_match(self::INSTANT, $at) !== 1) {
            return 'it has no issued_at of the form YYYY-MM-DDTHH:MM:SSZ';
        }
        if ($key['not_before'] !== null && $at < $key['not_before']) {
            return "it was issued at {$at}, before key {$key['id']} is valid ({$key['not_before']})";
        }
        if ($key['not_after'] !== null && $at >= $key['not_after']) {
            return "it was issued at {$at}, after key {$key['id']} was retired ({$key['not_after']})";
        }
        if (array_key_exists('frozen_signatures', $key) && ! in_array(self::digest($signed), $key['frozen_signatures'], true)) {
            return "it is signed by the retired key {$key['id']} but is not one the retired key had made before ".($key['not_after'] ?? 'it was retired');
        }

        return null;
    }

    public function verifies(array $signed): bool
    {
        return $this->refusal($signed) === null;
    }

    /**
     * Retire every key still active at $at -- `not_after` = $at, and the
     * signatures it made among $records frozen in -- and add $newPublicKey,
     * valid from $at. A key already retired keeps its own cutover. Only
     * records that VERIFY under the current list are frozen in, never junk.
     *
     * @param  iterable<array<string,mixed>>  $records  every record published so far
     */
    public function rotate(string $newPublicKey, string $at, iterable $records): self
    {
        if (preg_match(self::INSTANT, $at) !== 1) {
            throw new RuntimeException('The rotation time must be YYYY-MM-DDTHH:MM:SSZ.');
        }

        $made = [];
        foreach ($records as $record) {
            if (is_array($record) && $this->verifies($record)) {
                $made[$this->resolve($record)['id']][] = self::digest($record);
            }
        }

        $doc = $this->document();
        foreach ($doc['keys'] as &$k) {
            if ($k['not_after'] === null) {
                $k['not_after'] = $at;
                $k['frozen_signatures'] = array_values(array_unique([...($k['frozen_signatures'] ?? []), ...($made[$k['id']] ?? [])]));
                sort($k['frozen_signatures']);
            }
        }
        unset($k);
        $doc['keys'][] = self::entry($newPublicKey, $at, null);

        return self::fromDocument($doc);
    }

    /** The list as it is written to `lab-cert-keys.json`. @return array{v:int,keys:list<array<string,mixed>>} */
    public function document(): array
    {
        return ['v' => 1, 'keys' => array_map(static function (array $k): array {
            unset($k['raw']);

            return $k;
        }, $this->keys)];
    }

    /** The keys a person reads on /records/certificates. @return list<array<string,mixed>> */
    public function summary(): array
    {
        return array_map(static fn (array $k): array => [
            'id' => $k['id'],
            'not_before' => $k['not_before'],
            'not_after' => $k['not_after'],
            'unlabelled' => ($k['unlabelled'] ?? false) === true,
            'frozen' => isset($k['frozen_signatures']) ? count($k['frozen_signatures']) : null,
        ], $this->keys);
    }

    /** The key that signs now: the one with no not_after. */
    public function activeId(): ?string
    {
        foreach (array_reverse($this->keys) as $k) {
            if ($k['not_after'] === null) {
                return $k['id'];
            }
        }

        return null;
    }

    public function write(string $path): void
    {
        file_put_contents($path, json_encode($this->document(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /** sha256 hex over the raw signature bytes: what `frozen_signatures` lists. */
    public static function digest(array $signed): string
    {
        return hash('sha256', (string) base64_decode((string) ($signed[CertificateSigner::SIGNATURE_FIELD] ?? ''), true));
    }

    /** @return array<string,mixed> */
    private static function entry(string $rawPublicKey, ?string $notBefore, ?string $notAfter): array
    {
        return ['id' => self::keyId($rawPublicKey), 'public_key' => base64_encode($rawPublicKey), 'not_before' => $notBefore, 'not_after' => $notAfter];
    }

    /** @return array<string,mixed>|null */
    private function resolve(array $signed): ?array
    {
        return array_key_exists('key_id', $signed) ? $this->find($signed['key_id']) : $this->unlabelled();
    }

    /** @return array<string,mixed>|null */
    private function find(mixed $id): ?array
    {
        foreach ($this->keys as $k) {
            if ($k['id'] === $id) {
                return $k;
            }
        }

        return null;
    }

    /** @return array<string,mixed>|null */
    private function unlabelled(): ?array
    {
        foreach ($this->keys as $k) {
            if (($k['unlabelled'] ?? false) === true) {
                return $k;
            }
        }

        return null;
    }
}
