<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\MaintenanceException;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Sign and PUBLISH a maintenance exception for one security backport on an old
 * kit line, at `<package>/<version>.maintenance.json` in
 * Particle-Academy/lab-certificates. It runs nothing: `--check` records what the
 * caller already ran, and the record says no lab test did.
 */
final class LabMaintenanceExceptionCommand extends Command
{
    protected $signature = 'lab:maintenance-exception
        {package : The package REPO name, e.g. react-fancy}
        {version : The version being released, x.y.z}
        {commit : The full 40-character commit being released}
        {--line=0.4 : The maintenance line, one of lab.certify.maintenance_lines}
        {--reason= : What this security backport fixes (required)}
        {--check=* : A package check that passed on this commit, e.g. "vitest: 184 passed" (at least one)}';

    protected $description = 'Sign and publish an exception so one security backport on a maintenance line can release without a lab certificate.';

    public function handle(): int
    {
        try {
            // The key and the whole record BEFORE anything touches the remote.
            $signer = CertificateSigner::fromConfig();
            $signed = $signer->sign(MaintenanceException::record(
                (string) $this->argument('package'),
                (string) $this->argument('version'),
                (string) $this->argument('commit'),
                (string) $this->option('line'),
                (string) $this->option('reason'),
                (array) $this->option('check'),
                LabCertification::labCommit(),
                now()->utc()->toIso8601ZuluString(),
            ));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $json = json_encode(
            json_decode(CertificateSigner::canonical($signed), true, 512, JSON_THROW_ON_ERROR),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        try {
            $path = CertificatePublisher::fromConfig()->publishMaintenanceException($signed, $json);
        } catch (RuntimeException $e) {
            $this->line('');
            $this->line("  <fg=red;options=bold>REFUSED</> the maintenance exception for {$signed['package']} {$signed['version']} was not published.");
            $this->line('  '.str_replace("\n", "\n  ", $e->getMessage()));
            $this->line('');

            return self::FAILURE;
        }

        $this->line('');
        $this->line("  <fg=yellow;options=bold>MAINTENANCE EXCEPTION</> {$signed['package']} {$signed['version']} on {$signed['line']}: no lab test ran on this release.");
        $this->line('  commit: '.$signed['commit']);
        $this->line('  published: Particle-Academy/lab-certificates '.MaintenanceException::path($signed['package'], $signed['version']));
        $this->line('  local clone: '.$path);
        $this->line('');

        return self::SUCCESS;
    }
}
