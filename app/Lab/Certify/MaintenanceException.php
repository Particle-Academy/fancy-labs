<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * A signed MAINTENANCE EXCEPTION: one security backport on an old kit line may
 * be released although no lab test ran on it (owner, 2026-12-24, q_da0c33b0).
 * The lab tests the current kit only, so a patch on `0.4` can never earn a
 * certificate.
 *
 * Published by `lab:maintenance-exception` to Particle-Academy/lab-certificates
 * at `<package>/<version>.maintenance.json`, signed like a certificate:
 *
 *     {v:1, kind:"maintenance-exception", package, version, commit, line, reason,
 *      checks:[...], lab_tests:0, issued_at, lab_commit, key_id, signature}
 *
 * It names ONE package, version and commit, states which of the package's own
 * checks passed, and says `lab_tests: 0` in the signed body. `kind` keeps it
 * from being read as anything else: a certificate has none, and every reader of
 * a kind compares it exactly.
 *
 * The release side is `.ai/tools/verify-maintenance-exception.mjs`, which also
 * proves from git that the commit is a security patch on the line.
 */
final class MaintenanceException
{
    public const KIND = 'maintenance-exception';

    public const SUFFIX = '.maintenance.json';

    public const MAX_REASON = 1000;

    public const MAX_CHECK = 200;

    public const MAX_CHECKS = 50;

    /** Lines that serve one package's major only (owner, 2026-12-25, q_f04cf003). */
    private const SCOPES = ['5' => ['package' => 'react-fancy', 'major' => '5']];

    private const PACKAGE = '/\A[a-z0-9][a-z0-9-]*\z/';

    /**
     * Plain x.y.z. A prerelease is refused because `1.2.3-rc.maintenance` is a
     * legal prerelease whose CERTIFICATE path would be 1.2.3-rc's record path.
     */
    private const VERSION = '/\A(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\z/';

    private const COMMIT = '/\A[0-9a-f]{40}\z/';

    /**
     * @param  array<mixed>  $checks
     * @return array<string,mixed> the unsigned record
     */
    public static function record(string $package, string $version, string $commit, string $line, string $reason, array $checks, string $labCommit, string $issuedAt): array
    {
        if (preg_match(self::PACKAGE, $package) !== 1) {
            throw new RuntimeException('The package must be a repo name such as react-fancy.');
        }
        if (preg_match(self::VERSION, $version) !== 1) {
            throw new RuntimeException('The version must be a plain x.y.z, without a leading v or a prerelease part.');
        }
        if (preg_match(self::COMMIT, $commit) !== 1) {
            throw new RuntimeException('The commit must be the full 40-character lowercase SHA.');
        }

        $lines = array_values(array_filter((array) config('lab.certify.maintenance_lines'), 'is_string'));
        if (! in_array($line, $lines, true)) {
            throw new RuntimeException('Not a maintenance line (--line). Allowed by lab.certify.maintenance_lines: '.($lines === [] ? 'none' : implode(', ', $lines)).'.');
        }

        $scope = self::SCOPES[$line] ?? null;
        if ($scope !== null && ($package !== $scope['package'] || explode('.', $version)[0] !== $scope['major'])) {
            throw new RuntimeException("Line {$line} is for {$scope['package']} {$scope['major']}.x only.");
        }

        $reason = self::text($reason, 'reason (--reason)', self::MAX_REASON);

        if ($checks === []) {
            throw new RuntimeException('Name every package check that passed, one --check each, e.g. --check="vitest: 184 passed".');
        }
        if (count($checks) > self::MAX_CHECKS) {
            throw new RuntimeException('Name at most '.self::MAX_CHECKS.' checks.');
        }

        return [
            'v' => 1,
            'kind' => self::KIND,
            'package' => $package,
            'version' => $version,
            'commit' => $commit,
            'line' => $line,
            'reason' => $reason,
            'checks' => array_values(array_map(static fn (mixed $check): string => self::text((string) $check, 'check (--check)', self::MAX_CHECK), $checks)),
            'lab_tests' => 0,
            'issued_at' => $issuedAt,
            'lab_commit' => $labCommit,
        ];
    }

    public static function path(string $package, string $version): string
    {
        return $package.'/'.$version.self::SUFFIX;
    }

    /**
     * Why a signed record is NOT a maintenance exception for this package and
     * version, or null when it is. The git facts are the release gate's to check.
     *
     * @param  array<string,mixed>  $signed
     */
    public static function refusal(array $signed, string $package, string $version, LabKeys $keys): ?string
    {
        $refusal = $keys->refusal($signed);
        if ($refusal !== null) {
            return $refusal;
        }

        return match (true) {
            ($signed['kind'] ?? null) !== self::KIND => 'not a maintenance exception',
            ($signed['v'] ?? null) !== 1 => 'unsupported version',
            ($signed['package'] ?? null) !== $package => 'for another package',
            ($signed['version'] ?? null) !== $version => 'for another version',
            ($signed['lab_tests'] ?? null) !== 0 => 'does not say that no lab test ran',
            default => null,
        };
    }

    /** One trimmed, visible line of valid UTF-8. */
    private static function text(string $value, string $what, int $max): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            throw new RuntimeException("The {$what} is not valid UTF-8.");
        }

        $value = trim($value, ' ');
        if ($value === '') {
            throw new RuntimeException("The {$what} is empty. A maintenance exception says why it exists and what passed.");
        }
        if (strlen($value) > $max) {
            throw new RuntimeException("The {$what} is too long: at most {$max} bytes.");
        }
        // Control, format (bidi, zero-width) and line-separator characters.
        if (preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value) !== 0) {
            throw new RuntimeException("The {$what} contains a control or invisible character; use one plain line.");
        }

        return $value;
    }
}
