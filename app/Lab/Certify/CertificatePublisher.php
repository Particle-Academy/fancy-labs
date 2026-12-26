<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Publish a signed certificate (or exemption) to Particle-Academy/lab-certificates, at
 * `<package>/<version>.json`, through a local clone under `storage/`.
 *
 * The push uses whatever git credentials the machine already has; nothing here
 * holds a token. A certificate that did not reach the repo was not issued: the
 * release gates fetch it from there, so a failed push REFUSES, and the clone is
 * reset so no unpublished certificate sits in it looking issued.
 *
 * A version's certificate is not silently replaced by one for another commit.
 * A tag that already shipped is immutable, and so is what certified it; re-
 * certifying the SAME commit is allowed (it refreshes the runs cited).
 * Every clone operation holds the same filesystem lock. Publication succeeds
 * only after a fresh fetch of remote main contains the exact signed bytes.
 */
final class CertificatePublisher
{
    public function __construct(
        private readonly string $clone,
        private readonly string $remote,
    ) {}

    public static function fromConfig(): self
    {
        return new self((string) config('lab.certify.path'), (string) config('lab.certify.remote'));
    }

    /**
     * @param  array<string,mixed>  $signed
     * @return string the path inside the clone
     */
    public function publish(array $signed, string $json, bool $replace = false): string
    {
        // A certificate is the one record with no `kind`.
        self::requireKind($signed, null);
        $relative = $signed['package'].'/'.$signed['version'].'.json';

        return $this->withCloneLock(fn (): string => $this->commitAndPush(
            $relative, $json, "certify: {$signed['package']} {$signed['version']} at {$signed['commit']}", 'certificate', $signed, $replace,
        ));
    }

    /**
     * Publish a signed exemption (`lab:exempt`) at `<package>/exempt.json`. A
     * revocation is the same path: a signed record with `revoked: true` written
     * over the standing one.
     *
     * @param  array<string,mixed>  $signed
     * @return string the path inside the clone
     */
    public function publishExemption(array $signed, string $json): string
    {
        self::requireKind($signed, LabExemption::KIND);
        $verb = ($signed['revoked'] ?? null) === true ? 'revoke exemption' : 'exempt';

        return $this->withCloneLock(fn (): string => $this->commitAndPush(
            LabExemption::path((string) $signed['package']), $json, "{$verb}: {$signed['package']} -- {$signed['reason']}", 'exemption',
        ));
    }

    /**
     * Publish a signed maintenance exception at
     * `<package>/<version>.maintenance.json`. Refused, on every attempt against
     * the freshly synced remote, when the version already has a certificate or a
     * record that does not name this same commit.
     *
     * @param  array<string,mixed>  $signed
     * @return string the path inside the clone
     */
    public function publishMaintenanceException(array $signed, string $json): string
    {
        self::requireKind($signed, MaintenanceException::KIND);
        $relative = MaintenanceException::path((string) $signed['package'], (string) $signed['version']);
        $certificate = $signed['package'].'/'.$signed['version'].'.json';

        $guard = function () use ($signed, $relative, $certificate): void {
            if (file_exists($this->clone.'/'.$certificate)) {
                throw new RuntimeException("{$signed['package']} {$signed['version']} already has a lab certificate ({$certificate}); that decides its release, not a maintenance exception.");
            }
            $path = $this->clone.'/'.$relative;
            if (! file_exists($path)) {
                return;
            }
            $existing = json_decode((string) file_get_contents($path), true);
            $commit = is_array($existing) ? ($existing['commit'] ?? null) : null;
            if ($commit !== $signed['commit']) {
                throw new RuntimeException("lab-certificates already holds {$relative} for commit ".(is_string($commit) ? $commit : '(unreadable)').'. A version names one commit.');
            }
        };

        return $this->withCloneLock(fn (): string => $this->commitAndPush(
            $relative, $json, "maintenance exception: {$signed['package']} {$signed['version']} at {$signed['commit']}", 'maintenance exception', guard: $guard,
        ));
    }

    /**
     * Each publish method files exactly one kind of record.
     *
     * @param  array<string,mixed>  $signed
     */
    private static function requireKind(array $signed, ?string $kind): void
    {
        if (($signed['kind'] ?? null) !== $kind) {
            throw new RuntimeException('Refusing to publish a record of kind '.json_encode($signed['kind'] ?? null).' as '.($kind ?? 'a certificate').'.');
        }
    }

    /**
     * Remove the exact certificate and retain a signed audit in ONE remote
     * commit. A certificate hash in the audit path preserves multiple withdrawals
     * after fresh re-evaluations of the same version/commit. No reader schema
     * change is needed: the active path is absent, so existing gates refuse.
     */
    public function revoke(string $package, string $version, string $commit, string $reason, CertificateSigner $signer): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $package) !== 1
            || preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1
            || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1
            || trim($reason) === '' || strlen($reason) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $reason) === 1) {
            throw new RuntimeException('Revocation needs a valid repo, release version, full commit and single-line reason (at most 1000 bytes).');
        }

        return $this->withCloneLock(function () use ($package, $version, $commit, $reason, $signer): string {
            $active = "{$package}/{$version}.json";
            $original = null;
            $json = null;
            $audit = null;
            $lastFailure = 'remote readback did not prove withdrawal';
            try {
                for ($attempt = 1; $attempt <= 3; $attempt++) {
                    $this->sync();
                    $this->guardRevocationPath($active);
                    $path = $this->clone.'/'.$active;
                    if (is_file($path)) {
                        $blob = $this->run(['cat-file', 'blob', 'origin/main:'.$active]);
                        if (! $blob->successful()) {
                            throw new RuntimeException('Cannot read the exact remote certificate blob: '.trim($blob->errorOutput()));
                        }
                        $bytes = $blob->output();
                        $record = json_decode($bytes, true);
                        if (! is_array($record) || ($record['package'] ?? null) !== $package
                            || ($record['version'] ?? null) !== $version || ($record['commit'] ?? null) !== $commit) {
                            throw new RuntimeException("Remote {$active} does not name the exact package/version/commit requested; refusing to remove it.");
                        }
                        if ($original !== null && $bytes !== $original) {
                            throw new RuntimeException("Remote {$active} changed during revocation; refusing to delete another certificate.");
                        }
                        if ($original === null) {
                            $original = $bytes;
                            $digest = hash('sha256', $bytes);
                            $audit = "{$package}/revocations/{$version}-{$digest}.json";
                            $signed = $signer->sign([
                                'v' => 1, 'kind' => 'certificate-revocation', 'revoked' => true,
                                'package' => $package, 'version' => $version, 'commit' => $commit,
                                'certificate_sha256' => $digest, 'reason' => $reason,
                                'issued_at' => now()->utc()->toIso8601ZuluString(),
                                'lab_commit' => LabCertification::labCommit(),
                            ]);
                            $json = json_encode($signed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                        }
                        $this->guardRevocationPath($audit);
                        $auditPath = $this->clone.'/'.$audit;
                        if (file_exists($auditPath) && file_get_contents($auditPath) !== $json) {
                            throw new RuntimeException('A different immutable revocation audit already exists; refusing to overwrite it.');
                        }
                        File::ensureDirectoryExists(dirname($auditPath));
                        if (File::put($auditPath, $json) === false || ! unlink($path)) {
                            throw new RuntimeException('Cannot write the audit and remove the active certificate in the clone.');
                        }
                        $this->git(['add', '--', $active, $audit], 'stage the certificate withdrawal and audit');
                        $this->commit("revoke certificate: {$package} {$version} at {$commit} -- {$reason}", 'certificate revocation');
                        // A failed/losing push is never success. Fresh remote
                        // readback below either proves both effects or retries.
                        $push = $this->run(['push', 'origin', 'HEAD:main']);
                        $lastFailure = $push->successful() ? 'push succeeded but remote readback differed'
                            : 'git push failed: '.trim($push->errorOutput().$push->output());
                    } elseif ($original === null) {
                        throw new RuntimeException("Remote {$active} is absent; there is no exact certificate to revoke.");
                    }

                    $this->fetchMain();
                    $head = $this->run(['rev-parse', '--verify', 'refs/remotes/origin/main']);
                    if (! $head->successful()) {
                        throw new RuntimeException('Cannot resolve freshly fetched main after revocation.');
                    }
                    $tree = trim($head->output());
                    $remaining = $this->run(['ls-tree', '-z', '--name-only', $tree, '--', $active]);
                    // cat-file treats the argument as an object, avoiding git
                    // show's Windows filesystem ambiguity/long-path stat.
                    $proof = $this->run(['cat-file', 'blob', $tree.':'.$audit]);
                    if ($remaining->successful() && $remaining->output() === '' && $proof->successful() && $proof->output() === $json) {
                        return $audit;
                    }
                    if (! $remaining->successful()) {
                        $lastFailure .= ' Tree read failed: '.trim($remaining->errorOutput());
                    } elseif (! $proof->successful()) {
                        $lastFailure .= ' Audit read failed: '.trim($proof->errorOutput());
                    } elseif ($remaining->output() !== '') {
                        $lastFailure .= ' Active certificate still present.';
                    } else {
                        $lastFailure .= ' Audit bytes differ.';
                    }
                }

                throw new RuntimeException('Certificate NOT revoked: remote absence and exact signed audit could not both be verified after 3 attempts. '.$lastFailure);
            } catch (RuntimeException $e) {
                $reset = $this->run(['reset', '-q', '--hard', 'origin/main']);
                if (! $reset->successful()) {
                    throw new RuntimeException($e->getMessage().' The local certificate clone could not be restored: '.trim($reset->errorOutput()), previous: $e);
                }
                // reset removes tracked/staged changes. If staging itself
                // failed, delete only this invocation's exact, unpublished
                // audit file, never another file or any published history.
                if ($audit !== null && $json !== null) {
                    $present = $this->run(['ls-tree', '-z', '--name-only', 'origin/main', '--', $audit]);
                    $this->guardRevocationPath($audit);
                    $auditPath = $this->clone.'/'.$audit;
                    if ($present->successful() && $present->output() === '' && is_file($auditPath)
                        && file_get_contents($auditPath) === $json && ! unlink($auditPath)) {
                        throw new RuntimeException($e->getMessage().' Cannot remove this invocation\'s unpublished audit.', previous: $e);
                    }
                }
                throw $e;
            }
        });
    }

    /** Refuse repository symlinks anywhere on either withdrawal path. */
    private function guardRevocationPath(string $relative): void
    {
        $path = $this->clone;
        foreach (explode('/', $relative) as $part) {
            $path .= '/'.$part;
            if (is_link($path)) {
                throw new RuntimeException('A certificate withdrawal path contains a symlink; refusing it.');
            }
        }
    }

    /**
     * A file as the remote holds it now (synced first), decoded, or null.
     *
     * @return array<string,mixed>|null
     */
    public function current(string $relative): ?array
    {
        return $this->withCloneLock(function () use ($relative): ?array {
            $this->sync();
            $path = $this->clone.'/'.$relative;
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            return is_array($decoded) ? $decoded : null;
        });
    }

    /** Match the remote, so a reader of the clone sees what the gates see. */
    public function refresh(): string
    {
        return $this->withCloneLock(function (): string {
            $this->sync();

            return $this->clone;
        });
    }

    /**
     * @param  array<string,mixed>|null  $signed
     * @param  (callable(): void)|null  $guard  throws to refuse; run after every sync
     */
    private function commitAndPush(string $relative, string $json, string $message, string $what, ?array $signed = null, bool $replace = false, ?callable $guard = null): string
    {
        $path = $this->clone.'/'.$relative;
        $lastFailure = 'remote main does not contain the exact signed bytes';

        try {
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $this->sync();
                if ($guard !== null) {
                    $guard();
                }
                // Another machine may have won the push. Check its version's
                // commit again on EVERY retry, never blindly overwrite it.
                if ($signed !== null && ! $replace && is_file($path)) {
                    $existing = json_decode((string) file_get_contents($path), true);
                    if (is_array($existing) && ($existing['commit'] ?? null) !== $signed['commit']) {
                        $commit = $existing['commit'] ?? '(missing)';
                        throw new RuntimeException("lab-certificates already holds {$relative} for commit {$commit}. A version names one commit; pass --replace only if that tag never shipped.");
                    }
                }

                File::ensureDirectoryExists(dirname($path));
                if (File::put($path, $json) === false) {
                    throw new RuntimeException("Cannot write the {$what} to the clone.");
                }
                $this->git(['add', '--', $relative], "stage the {$what}");
                $diff = $this->run(['diff', '--cached', '--quiet']);
                if ($diff->exitCode() !== 0 && $diff->exitCode() !== 1) {
                    throw new RuntimeException("Cannot inspect the staged {$what}: ".trim($diff->errorOutput()));
                }
                if ($diff->exitCode() === 1) {
                    $this->commit($message, $what);
                    $push = $this->run(['push', 'origin', 'HEAD:main']);
                    $lastFailure = $push->successful()
                        ? 'remote main does not contain the exact signed bytes after the push'
                        : 'git push failed: '.trim($push->errorOutput().$push->output());
                }

                // Push exit 0 (or an empty local diff) is not publication proof.
                // Pin a freshly fetched remote tree and read its blob, not the
                // working file or this invocation's potentially discarded HEAD.
                $this->fetchMain();
                $head = $this->run(['rev-parse', '--verify', 'refs/remotes/origin/main']);
                if (! $head->successful()) {
                    throw new RuntimeException('Cannot resolve freshly fetched lab-certificates main.');
                }
                $readback = $this->run(['show', trim($head->output()).':'.$relative]);
                if ($readback->successful() && $readback->output() === $json) {
                    return $path;
                }
            }

            throw new RuntimeException("The {$what} was NOT published: {$relative} could not be verified on remote main after 3 attempts. {$lastFailure}");
        } catch (RuntimeException $e) {
            // Leave no locally issued-looking certificate after a refusal.
            $this->run(['reset', '-q', '--hard', 'origin/main']);
            throw $e;
        }
    }

    private function commit(string $message, string $what): void
    {
        // The machine's git identity unless one is configured (tests and CI).
        $identity = [];
        foreach (['name', 'email'] as $field) {
            $value = (string) config('lab.certify.author_'.$field, '');
            if ($value !== '') {
                $identity = [...$identity, '-c', "user.{$field}={$value}"];
            }
        }
        $result = $this->run([...$identity, 'commit', '-q', '-m', $message]);
        if (! $result->successful()) {
            throw new RuntimeException("Cannot commit the {$what}: ".trim($result->errorOutput().$result->output()));
        }
    }

    /**
     * A stable sibling file survives clone resets and initial clone creation.
     * Do not unlink it: waiters must all keep locking the same inode.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function withCloneLock(callable $operation): mixed
    {
        File::ensureDirectoryExists(dirname($this->clone));
        $lock = @fopen($this->clone.'.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the lab-certificates clone lock.');
        }
        try {
            $deadline = microtime(true) + 30;
            while (! flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Timed out waiting for another lab-certificates operation. Nothing was published; retry after it finishes.');
                }
                usleep(50000);
            }

            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function fetchMain(): void
    {
        $this->git(['fetch', '-q', '--no-tags', 'origin', '+refs/heads/main:refs/remotes/origin/main'], 'read remote lab-certificates main');
    }

    /** Clone if needed, then match the remote exactly. */
    private function sync(): void
    {
        if (! is_dir($this->clone.'/.git')) {
            if (is_dir($this->clone) && array_diff((array) scandir($this->clone), ['.', '..']) !== []) {
                throw new RuntimeException("{$this->clone} exists and is not a clone of lab-certificates. Move it aside; certificates are published from a clone.");
            }

            File::ensureDirectoryExists(dirname($this->clone));
            $repository = new CertificateGit($this->clone);
            File::ensureDirectoryExists($repository->root());
            $clone = Process::path($repository->root())->env($repository->environment())
                ->run($repository->initialiseCommand());
            if (! $clone->successful()) {
                throw new RuntimeException('Cannot initialize the private certificate clone: '.trim($clone->errorOutput()));
            }
            $this->git(['remote', 'add', '--', 'origin', $this->remote], 'set the private certificate remote');
        }

        $this->fetchMain();
        $this->git(['checkout', '-q', '-B', 'main', 'origin/main'], 'check out lab-certificates main');
        $this->git(['reset', '-q', '--hard', 'origin/main'], 'reset the clone to the remote');
    }

    /** @param list<string> $args */
    private function git(array $args, string $what): void
    {
        $result = $this->run($args);

        if (! $result->successful()) {
            throw new RuntimeException("Cannot {$what}: ".trim($result->errorOutput().$result->output()));
        }
    }

    /** @param list<string> $args */
    private function run(array $args): ProcessResult
    {
        $repository = new CertificateGit($this->clone);

        return Process::path($repository->root())->env($repository->environment())->timeout(120)->run($repository->command($args));
    }
}
