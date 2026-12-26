<?php

declare(strict_types=1);

namespace App\Lab\Records;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\LabExemption;
use App\Lab\Certify\LabKeys;
use App\Lab\Certify\MaintenanceException;
use App\Lab\Certify\PythonCoverageCorrections;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Everything `lab:certify`, `lab:exempt`, `lab:maintenance-exception`,
 * `lab:benchmark` and `lab:certify-keygen` leave behind, for /records/certificates. Read-only.
 *
 * ## Reads the local clone, never the network
 *
 * A page load does not fetch (see LabController). The certificates and
 * exemptions are read from the clone `lab:certify` publishes through, and the
 * page says which commit that clone is at and when it last fetched, so a stale
 * clone reads as stale rather than as the truth. `lab:certify --coverage`
 * refreshes the clone first; that is the one difference, and it is stated.
 *
 * ## Exemptions are read FOR THE LAB GATE (ExemptionScopeTest)
 *
 * This lists the lab gate's exemptions so a person can audit them. It takes no
 * package out of any drift watcher, which is what that scope rule protects.
 */
final class CertificateLedger
{
    /** @return array<string,mixed> */
    public function present(): array
    {
        $dir = rtrim((string) config('lab.certify.path'), '/\\');
        $keys = $this->keys();
        $certificates = [];
        $exemptions = [];
        $maintenance = [];

        foreach (glob($dir.'/*/*.json') ?: [] as $file) {
            $package = basename(dirname($file));
            $relative = $package.'/'.basename($file);
            $signed = json_decode((string) file_get_contents($file), true);
            // By file name as well as kind, so a malformed one is not shown as
            // a malformed certificate, nor a misfiled one as a certificate.
            if (str_ends_with($file, MaintenanceException::SUFFIX) || (is_array($signed) && ($signed['kind'] ?? null) === MaintenanceException::KIND)) {
                $maintenance[] = $this->maintenance($package, $relative, is_array($signed) ? $signed : [], $keys);

                continue;
            }
            if (! is_array($signed)) {
                $certificates[] = ['package' => $package, 'path' => $relative, 'malformed' => true];

                continue;
            }
            $verifies = $keys !== null && $keys->verifies($signed);
            $keyId = is_string($signed['key_id'] ?? null) ? $signed['key_id'] : null;

            if (basename($file) === LabExemption::FILE) {
                $refusal = $keys === null ? 'the lab key list is missing or invalid' : LabExemption::refusal($signed, $package, $keys);
                $exemptions[] = [
                    'package' => $package,
                    'reason' => (string) ($signed['reason'] ?? ''),
                    'revoked' => ($signed['revoked'] ?? null) === true,
                    'standing' => $refusal === null,
                    'refusal' => $refusal,
                    'issued_at' => $signed['issued_at'] ?? null,
                    'lab_commit' => $signed['lab_commit'] ?? null,
                    'verifies' => $verifies,
                    'key_id' => $keyId,
                    'path' => $relative,
                    'url' => $this->publishedUrl($relative),
                ];

                continue;
            }

            $certificates[] = [
                'package' => (string) ($signed['package'] ?? $package),
                'version' => (string) ($signed['version'] ?? basename($file, '.json')),
                'commit' => $signed['commit'] ?? null,
                'ecosystem' => $signed['ecosystem'] ?? null,
                'tests' => array_values((array) ($signed['tests'] ?? [])),
                'benchmarks' => array_values((array) ($signed['benchmarks'] ?? [])),
                'known_red' => array_values((array) ($signed['known_red'] ?? [])),
                'paid_runs' => $signed['paid_runs'] ?? null,
                // Which verdicts its lanes had to pass. A certificate from before
                // JudgingPolicy has no field, and every one of those was judged
                // on both verdicts: shown as `full`, flagged as not recorded.
                'judged' => is_string($signed['judged'] ?? null) ? $signed['judged'] : 'full',
                'judged_ruling' => is_string($signed['judged_ruling'] ?? null) ? $signed['judged_ruling'] : null,
                'judged_recorded' => is_string($signed['judged'] ?? null),
                // Every ruling it rests on; one written before judged_rulings
                // existed rests on its one judged_ruling, if any.
                'judged_rulings' => is_array($signed['judged_rulings'] ?? null)
                    ? array_values(array_filter($signed['judged_rulings'], 'is_string'))
                    : (is_string($signed['judged_ruling'] ?? null) ? [$signed['judged_ruling']] : []),
                // Whether model lanes counted. Before q_67be4e16 they always did.
                'model_lanes' => is_string($signed['model_lanes'] ?? null) ? $signed['model_lanes'] : 'counted',
                'lab_commit' => $signed['lab_commit'] ?? null,
                'issued_at' => $signed['issued_at'] ?? null,
                'verifies' => $verifies,
                // Which lab key signed it; null = before key ids (the unlabelled key).
                'key_id' => $keyId,
                // A certificate is filed at <package>/<version>.json: one that
                // names another package or version is not what its path says.
                'path_matches' => ($signed['package'] ?? null) === $package && ($signed['version'] ?? null).'.json' === basename($file),
                'path' => $relative,
                'url' => $this->publishedUrl($relative),
            ];
        }

        usort($certificates, static fn (array $a, array $b): int => [$a['package'], $b['issued_at'] ?? ''] <=> [$b['package'], $a['issued_at'] ?? '']);
        usort($maintenance, static fn (array $a, array $b): int => [$a['package'], $b['issued_at'] ?? ''] <=> [$b['package'], $a['issued_at'] ?? '']);
        usort($exemptions, static fn (array $a, array $b): int => $a['package'] <=> $b['package']);

        $standing = [];
        foreach ($exemptions as $e) {
            if ($e['standing']) {
                $standing[$e['package']] = $e;
            }
        }

        return [
            'clone' => $this->clone($dir),
            'public_key' => $this->publicKeyInfo(),
            'certificates' => $certificates,
            'revocations' => $this->revocations($dir, $keys),
            'exemptions' => $exemptions,
            'maintenance_exceptions' => $maintenance,
            'benchmarks' => array_map(fn (array $b): array => $b + ['test_titles' => $this->titles($b['tests'])], (new Benchmarks)->all()),
            'coverage' => (new CoverageReport(app(LabCertification::class)))->rows($standing),
            'python_corrections' => app(PythonCoverageCorrections::class)->records(),
            'python_canonical_bindings' => app(PythonCoverageCorrections::class)->bindings(),
            'python_correction_health' => app(PythonCoverageCorrections::class)->health(),
        ];
    }

    /**
     * One maintenance exception, judged against the path it is filed at.
     *
     * @param  array<string,mixed>  $signed
     * @return array<string,mixed>
     */
    private function maintenance(string $package, string $relative, array $signed, ?LabKeys $keys): array
    {
        $version = basename($relative, MaintenanceException::SUFFIX);
        $string = static fn (string $field): ?string => is_string($signed[$field] ?? null) ? $signed[$field] : null;

        return [
            'package' => $package,
            'version' => $version,
            'commit' => $string('commit'),
            'line' => $string('line'),
            'reason' => $string('reason'),
            'checks' => array_values(array_filter((array) ($signed['checks'] ?? []), 'is_string')),
            'issued_at' => $string('issued_at'),
            'refusal' => $keys === null ? 'the lab key list is missing or invalid' : MaintenanceException::refusal($signed, $package, $version, $keys),
            'path' => $relative,
            'url' => $this->publishedUrl($relative),
        ];
    }

    /** Signed withdrawal history, separate from active release certificates. */
    private function revocations(string $dir, ?LabKeys $keys): array
    {
        $rows = [];
        foreach (glob($dir.'/*/revocations/*.json') ?: [] as $file) {
            $packageDir = dirname($file, 2);
            if (is_link($file) || is_link(dirname($file)) || is_link($packageDir)) {
                continue;
            }
            $package = basename($packageDir);
            $relative = $package.'/revocations/'.basename($file);
            $record = json_decode((string) file_get_contents($file), true);
            if (! is_array($record)) {
                $rows[] = ['package' => $package, 'path' => $relative, 'malformed' => true,
                    'verifies' => false, 'path_matches' => false, 'url' => $this->publishedUrl($relative)];

                continue;
            }
            $version = (string) ($record['version'] ?? '');
            $digest = (string) ($record['certificate_sha256'] ?? '');
            $validIdentity = preg_match('/^[a-z0-9][a-z0-9-]*$/', $package) === 1
                && preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) === 1
                && preg_match('/^[0-9a-f]{64}$/', $digest) === 1;
            $rows[] = [
                'package' => $package, 'version' => $version, 'commit' => $record['commit'] ?? null,
                'reason' => (string) ($record['reason'] ?? ''), 'issued_at' => $record['issued_at'] ?? null,
                'certificate_sha256' => $digest, 'verifies' => $keys !== null && $keys->verifies($record),
                'path_matches' => $validIdentity && ($record['package'] ?? null) === $package
                    && ($record['v'] ?? null) === 1 && ($record['kind'] ?? null) === 'certificate-revocation'
                    && ($record['revoked'] ?? null) === true && basename($file) === $version.'-'.$digest.'.json',
                'active_certificate_present' => $validIdentity && is_file($dir.'/'.$package.'/'.$version.'.json'),
                'path' => $relative, 'url' => $this->publishedUrl($relative),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$a['package'], $b['issued_at'] ?? ''] <=> [$b['package'], $a['issued_at'] ?? '']);

        return $rows;
    }

    private function keys(): ?LabKeys
    {
        try {
            return LabExemption::keys();
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * The key list: which key signs now (`fingerprint`, its key id) and every
     * key with its window, so a rotation is visible here as well as in git.
     *
     * @return array{path:string, fingerprint:?string, present:bool, keys:list<array<string,mixed>>}
     */
    private function publicKeyInfo(): array
    {
        $keys = $this->keys();

        return [
            'path' => LabKeys::FILE,
            'present' => $keys !== null,
            'fingerprint' => $keys?->activeId(),
            'keys' => $keys?->summary() ?? [],
        ];
    }

    /** The clone's HEAD and last fetch, read from .git -- nothing is spawned. @return array<string,mixed> */
    private function clone(string $dir): array
    {
        $git = $dir.'/.git';
        $head = is_file($git.'/HEAD') ? trim((string) file_get_contents($git.'/HEAD')) : null;
        $sha = null;
        if ($head !== null && str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            if (is_file($git.'/'.$ref)) {
                $sha = trim((string) file_get_contents($git.'/'.$ref));
            } elseif (is_file($git.'/packed-refs') && preg_match('/^([0-9a-f]{40}) '.preg_quote($ref, '/').'$/m', (string) file_get_contents($git.'/packed-refs'), $m) === 1) {
                $sha = $m[1];
            }
        } elseif ($head !== null && preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
            $sha = $head;
        }
        $fetched = is_file($git.'/FETCH_HEAD') ? filemtime($git.'/FETCH_HEAD') : false;

        return [
            'exists' => is_dir($git),
            'commit' => $sha,
            'fetched_at' => $fetched === false ? null : gmdate('Y-m-d\TH:i:s\Z', $fetched),
            'remote' => $this->webRoot(),
        ];
    }

    private function webRoot(): ?string
    {
        $remote = (string) config('lab.certify.remote');

        return preg_match('#github\.com[/:]([^/]+/[^/]+?)(?:\.git)?/?$#', $remote, $m) === 1 ? 'https://github.com/'.$m[1] : null;
    }

    private function publishedUrl(string $relative): ?string
    {
        $root = $this->webRoot();

        return $root === null ? null : $root.'/blob/main/'.implode('/', array_map('rawurlencode', explode('/', $relative)));
    }

    /** @param list<int> $ids @return array<int,string> */
    private function titles(array $ids): array
    {
        return DB::table('lab_tests')->whereIn('id', $ids)->pluck('title', 'id')->map(fn ($t): string => (string) $t)->all();
    }
}
