<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * An exemption covers the LAB GATE ONLY (owner, 2026-11-11). An exempt package
 * stays in every drift watcher: dependency-at-latest, the dogfood checks, schema
 * alignment. So nothing in the lab may read an exemption except `lab:exempt`,
 * `lab:certify --coverage` and the classes behind them.
 *
 * Each entry in ALLOWED is a claim that the file reads exemptions FOR THE LAB
 * GATE; adding one is a decision, not a fix for a red test.
 */
final class ExemptionScopeTest extends TestCase
{
    private const ALLOWED = [
        'app/Lab/Certify/LabExemption.php',
        'app/Lab/Certify/CertificatePublisher.php',
        'app/Console/Commands/LabExemptCommand.php',
        'app/Console/Commands/LabCertifyCommand.php',
        // /records/certificates lists the lab gate's exemptions so the owner can
        // audit them (owner, 2026-11-12: the UI must show what the CLI did). It
        // reads them FOR the lab gate, to display; it gates and watches nothing.
        'app/Lab/Records/CertificateLedger.php',
    ];

    /** Every way to reach an exemption: the class, the file name, the kind. */
    private const READS = '/LabExemption|exempt\.json|[\'"]exemption[\'"]/';

    public function test_nothing_outside_the_lab_gate_reads_an_exemption(): void
    {
        $visited = 0;
        $offenders = [];

        foreach (['app', 'config', 'routes', 'database', 'lanes', 'resources/js', 'bootstrap'] as $dir) {
            $root = base_path($dir);
            if (! is_dir($root)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! preg_match('/\.(php|ts|tsx|mjs|js|py|sh)$/', $file->getFilename()) || str_contains($file->getPathname(), 'node_modules')) {
                    continue;
                }
                $visited++;
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                if (! in_array($relative, self::ALLOWED, true) && preg_match(self::READS, (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = $relative;
                }
            }
        }

        // A scan that visited nothing proves nothing.
        $this->assertGreaterThan(100, $visited, "the scan visited only {$visited} files");
        $this->assertSame([], $offenders, 'These read a lab exemption outside the lab gate. An exemption must not take a package out of any drift watcher.');
    }

    public function test_the_scan_catches_a_reader(): void
    {
        // The instrument, proven: each way of reading an exemption matches.
        foreach (['LabExemption::standing($d, $k)', "glob('*/exempt.json')", "\$r['kind'] === 'exemption'"] as $reader) {
            $this->assertSame(1, preg_match(self::READS, $reader), $reader);
        }
        $this->assertSame(0, preg_match(self::READS, 'exempted from tax'));
    }

    public function test_every_allowed_file_exists(): void
    {
        // A stale entry is an allowance nobody is using, waiting for a reader.
        foreach (self::ALLOWED as $file) {
            $this->assertFileExists(base_path($file));
        }
    }
}
