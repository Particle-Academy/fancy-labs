<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * A signed package EXEMPTION from the lab-certificate gate: a supporting package
 * that is not part of the kit releases without a lab certificate.
 *
 * Published by `lab:exempt` to Particle-Academy/lab-certificates at
 * `<package>/exempt.json`, signed by the same key and canonical form as a
 * certificate (CertificateSigner), with a shape a certificate never has:
 *
 *     {v:1, kind:"exemption", package, reason, revoked, issued_at, lab_commit, signature}
 *
 * `kind` keeps the two from being mistaken for each other: a certificate has no
 * `kind`, and the verifier refuses one that does; an exemption has no version,
 * commit or tests. Revoking is a NEW signed record with `revoked: true` written
 * over the old one, never a deletion, so the current tree always states the
 * lab's latest word with a signature and a reason.
 *
 * ## Scope: the LAB GATE ONLY (owner, 2026-11-11)
 *
 * An exempt package stays in every drift watcher -- dependency-at-latest, the
 * dogfood checks, schema alignment. Nothing may read an exemption except the
 * verifier (`.ai/tools/verify-lab-cert.mjs`), `lab:exempt` and
 * `lab:certify --coverage`. ExemptionScopeTest fails if anything else does.
 */
final class LabExemption
{
    public const KIND = 'exemption';

    public const FILE = 'exempt.json';

    public const PACKAGE = '/^[a-z0-9][a-z0-9-]*$/';

    /** @return array<string,mixed> the unsigned record */
    public static function record(string $package, string $reason, bool $revoked, string $labCommit, string $issuedAt): array
    {
        if (preg_match(self::PACKAGE, $package) !== 1) {
            throw new RuntimeException('The package must be a repo name such as holy-sheet-js.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('An exemption needs a reason (--reason="..."). Every exemption says why the lab does not gate the package.');
        }

        return [
            'v' => 1,
            'kind' => self::KIND,
            'package' => $package,
            'reason' => $reason,
            'revoked' => $revoked,
            'issued_at' => $issuedAt,
            'lab_commit' => $labCommit,
        ];
    }

    public static function path(string $package): string
    {
        return $package.'/'.self::FILE;
    }

    /**
     * Why a signed record is NOT a standing exemption for $package, or null when
     * it is. The same rules as the Node verifier.
     *
     * @param  array<string,mixed>  $signed
     */
    public static function refusal(array $signed, string $package, LabKeys $keys): ?string
    {
        $refusal = $keys->refusal($signed);
        if ($refusal !== null) {
            return $refusal;
        }

        return match (true) {
            ($signed['kind'] ?? null) !== self::KIND => 'not an exemption',
            ($signed['v'] ?? null) !== 1 => 'unsupported version',
            ($signed['package'] ?? null) !== $package => 'for another package',
            ($signed['revoked'] ?? null) === true => 'revoked',
            ($signed['revoked'] ?? null) !== false => 'does not say it is unrevoked',
            ! is_string($signed['reason'] ?? null) || trim($signed['reason']) === '' => 'no reason',
            default => null,
        };
    }

    /**
     * Every standing exemption in a lab-certificates checkout, by package.
     * Anything that fails to verify is left out, never counted.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function standing(string $dir, LabKeys $keys): array
    {
        $found = [];

        foreach (glob($dir.'/*/'.self::FILE) ?: [] as $file) {
            $package = basename(dirname($file));
            $signed = json_decode((string) file_get_contents($file), true);

            if (is_array($signed) && self::refusal($signed, $package, $keys) === null) {
                $found[$package] = $signed;
            }
        }

        ksort($found);

        return $found;
    }

    /** The lab's committed key list (LabKeys). */
    public static function keys(): LabKeys
    {
        return LabKeys::fromConfig();
    }
}
