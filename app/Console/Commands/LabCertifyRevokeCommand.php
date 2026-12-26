<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use Illuminate\Console\Command;
use RuntimeException;

/** Withdraw an exact published certificate; existing release readers see 404. */
final class LabCertifyRevokeCommand extends Command
{
    protected $signature = 'lab:certify-revoke
        {package : The package repo name}
        {version : The exact release version without a leading v}
        {commit : The full commit named by the certificate being withdrawn}
        {--reason= : Required single-line audit reason}';

    protected $description = 'Remove an exact remote certificate and publish a signed revocation audit atomically.';

    public function handle(): int
    {
        try {
            $path = CertificatePublisher::fromConfig()->revoke(
                (string) $this->argument('package'), (string) $this->argument('version'),
                strtolower((string) $this->argument('commit')), trim((string) $this->option('reason')),
                CertificateSigner::fromConfig(),
            );
        } catch (RuntimeException $e) {
            $this->error('Certificate NOT revoked: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line('REVOKED '.$this->argument('package').' '.$this->argument('version').' at '.strtolower((string) $this->argument('commit')));
        $this->line('Remote active certificate absent; signed audit verified: '.$path);

        return self::SUCCESS;
    }
}
