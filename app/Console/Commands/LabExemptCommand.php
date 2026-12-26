<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\CertificatePublisher;
use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\LabExemption;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Sign and PUBLISH an exemption from the lab-certificate gate for a supporting
 * package that is not part of the kit, at `<package>/exempt.json` in
 * Particle-Academy/lab-certificates. The verifier accepts it only when the
 * release has NO certificate; a certificate that is present still decides.
 *
 * Only the lab key can exempt, and every exemption carries a reason.
 * `--revoke` publishes a signed `revoked: true` record over the standing one.
 *
 * The LAB GATE ONLY: an exempt package stays in every drift watcher.
 */
final class LabExemptCommand extends Command
{
    protected $signature = 'lab:exempt
        {package : The package REPO name, e.g. docs-mcp}
        {--reason= : Why the lab does not gate this package (required, also for --revoke)}
        {--revoke : Revoke the standing exemption}';

    protected $description = 'Sign and publish an exemption from the lab-certificate gate for a supporting package that is not part of the kit.';

    public function handle(): int
    {
        $package = (string) $this->argument('package');
        $revoke = (bool) $this->option('revoke');

        if (preg_match(LabExemption::PACKAGE, $package) !== 1) {
            $this->error('The package must be a repo name such as docs-mcp.');

            return self::FAILURE;
        }

        try {
            // The key and the shape BEFORE anything touches the remote.
            $signer = CertificateSigner::fromConfig();
            $record = LabExemption::record($package, (string) $this->option('reason'), $revoke, LabCertification::labCommit(), now()->utc()->toIso8601ZuluString());
            $publisher = CertificatePublisher::fromConfig();

            if ($revoke) {
                $standing = $publisher->current(LabExemption::path($package));
                if ($standing === null || LabExemption::refusal($standing, $package, LabExemption::keys()) !== null) {
                    $this->error("{$package} has no standing exemption to revoke.");

                    return self::FAILURE;
                }
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $signed = $signer->sign($record);
        $json = json_encode(
            json_decode(CertificateSigner::canonical($signed), true, 512, JSON_THROW_ON_ERROR),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";

        try {
            $path = $publisher->publishExemption($signed, $json);
        } catch (RuntimeException $e) {
            $this->line('');
            $this->line("  <fg=red;options=bold>REFUSED</> the exemption for {$package} was not published.");
            $this->line('  '.str_replace("\n", "\n  ", $e->getMessage()));
            $this->line('');

            return self::FAILURE;
        }

        $this->line('');
        $this->line($revoke
            ? "  <fg=yellow;options=bold>REVOKED</> {$package}: its releases need a lab certificate again."
            : "  <fg=green;options=bold>EXEMPT</> {$package}: releases without a lab certificate (the lab gate only).");
        $this->line('  reason: '.$signed['reason']);
        $this->line('  published: Particle-Academy/lab-certificates '.LabExemption::path($package));
        $this->line('  local clone: '.$path);
        $this->line('');

        return self::SUCCESS;
    }
}
