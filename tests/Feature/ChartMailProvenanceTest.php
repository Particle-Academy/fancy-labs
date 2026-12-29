<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ChartMail\ChartMailHost;
use App\Lab\ChartMail\ChartMailUsage;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use LabChartMail\Provenance;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ChartMailEvidence;
use Tests\TestCase;

final class ChartMailProvenanceTest extends TestCase
{
    private function host(): array
    {
        ChartMailHost::load();
        $root = storage_path('framework/testing/chart-mail-proof-'.bin2hex(random_bytes(8)));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        File::ensureDirectoryExists($root.'/host/vendor/composer');
        File::copyDirectory(ChartMailHost::overlay(), $root.'/host/app');
        config(['lab.certify.candidates' => $root.'/absent-registry.json', 'lab.kit_site.root' => $root.'/kit']);
        $packages = [];
        foreach (ChartMailHost::PACKAGES as $repo => $name) {
            $path = $repo === 'fancy-cms' ? 'src/Charts/ChartImage.php' : 'src/Render/Drawing.php';
            File::ensureDirectoryExists(dirname($root.'/host/vendor/'.$name.'/'.$path));
            File::put($root.'/host/vendor/'.$name.'/'.$path, '<?php // Synthetic ledger control; not native execution.');
            $packages[] = ['name' => $name, 'version' => $repo === 'fancy-cms' ? 'v0.13.0' : 'v0.10.0',
                'source' => ['url' => 'https://github.com/Particle-Academy/'.$repo.'.git', 'reference' => str_repeat($repo === 'fancy-cms' ? 'a' : 'b', 40)]];
        }
        File::put($root.'/host/composer.json', '{}');
        File::put($root.'/host/composer.lock', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        File::put($root.'/host/vendor/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        File::put($root.'/host/lab-candidates.json', '[]');
        $marker = ['candidates' => [], 'packages' => Provenance::packages($root.'/host', []),
            'overlay' => ConnectorForwardPackages::overlayHash(ChartMailHost::overlay()),
            'manifest_sha256' => hash_file('sha256', $root.'/host/composer.json'), 'lock_sha256' => hash_file('sha256', $root.'/host/composer.lock')];
        File::put($root.'/host/.chart-mail-host.json', json_encode($marker, JSON_THROW_ON_ERROR));

        return [$root, $marker, $packages];
    }

    public function test_internal_distribution_file_links_are_fingerprinted_but_never_escape(): void
    {
        [$root] = $this->host();
        $package = $root.'/host/vendor/particle-academy/fine-print';
        File::put($package.'/CONTRIBUTING.md', 'Public package guidance.');
        if (! @symlink($package.'/CONTRIBUTING.md', $package.'/CLAUDE.md')) {
            $this->markTestSkipped('This filesystem cannot create file symlinks; the native released-host capture checks distribution links.');
        }
        $this->assertSame(hash('sha256', 'Public package guidance.'), Provenance::files($package)['CLAUDE.md']);
        $this->assertSame(['CLAUDE.md' => 'CONTRIBUTING.md'], Provenance::links($package));
        unlink($package.'/CLAUDE.md');
        File::put($root.'/outside.txt', 'Outside package.');
        $this->assertTrue(symlink($root.'/outside.txt', $package.'/CLAUDE.md'));
        $this->expectException(RuntimeException::class);
        Provenance::files($package);
    }

    public static function hostFaults(): array
    {
        $ledger = 'Chart-mail installed and locked package identity differ: particle-academy/fancy-cms.';

        return [
            'installed-reference' => ['installed-reference', $ledger],
            'installed-version' => ['installed-version', $ledger],
            'installed-missing' => ['installed-missing', 'Chart-mail package identity is missing or repeated: particle-academy/fancy-cms.'],
            'code' => ['code', 'Chart-mail host source bytes changed after build.'],
            'manifest' => ['manifest', 'Chart-mail host manifest or lock changed.'],
            'lock' => ['lock', 'Chart-mail host manifest or lock changed.'],
            'candidate-marker' => ['candidate-marker', 'Chart-mail candidate marker changed after build.'],
            'driver' => ['driver', 'Chart-mail consumer driver changed after its build.'],
        ];
    }

    #[DataProvider('hostFaults')]
    public function test_both_ledgers_and_own_source_bytes_are_rechecked(string $fault, string $message): void
    {
        [$root, , $packages] = $this->host();
        $this->assertCount(2, ChartMailHost::verify($root.'/host'));
        $file = match ($fault) {
            'installed-reference', 'installed-version', 'installed-missing' => '/host/vendor/composer/installed.json',
            'code' => '/host/vendor/particle-academy/fine-print/src/Render/Drawing.php', 'manifest' => '/host/composer.json',
            'lock' => '/host/composer.lock', 'candidate-marker' => '/host/lab-candidates.json', 'driver' => '/host/app/ChartMail.php',
        };
        if ($fault === 'installed-reference') {
            $packages[0]['source']['reference'] = str_repeat('d', 40);
        } elseif ($fault === 'installed-version') {
            $packages[0]['version'] = 'v0.99.0';
        }
        $bytes = match ($fault) {
            'installed-reference', 'installed-version' => json_encode(['packages' => $packages], JSON_THROW_ON_ERROR),
            'candidate-marker' => '{"unexpected":true}',
            'manifest' => '{"changed":true}',
            default => '{}',
        };
        File::put($root.$file, $bytes);
        $failure = null;
        try {
            ChartMailHost::verify($root.'/host');
        } catch (RuntimeException $error) {
            $failure = $error;
        }
        // Assertions must stay outside the RuntimeException catch: PHPUnit failures inherit it too.
        $this->assertInstanceOf(RuntimeException::class, $failure, 'Tampering was accepted: '.$fault);
        $this->assertSame($message, $failure->getMessage());
    }

    public function test_a_release_is_never_relabelled_as_a_candidate_even_with_the_same_version(): void
    {
        [$root, $marker] = $this->host();
        $selected = [];
        foreach ($marker['packages'] as $repo => $package) {
            $selected[$repo] = $package + ['path' => '/fixture/selected/'.$repo];
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('replaced by a released or different install');
        Provenance::packages($root.'/host', $selected);
    }

    public function test_selected_bytes_are_checked_even_when_both_candidate_ledgers_agree(): void
    {
        [$root, $marker, $packages] = $this->host();
        $selected = [];
        foreach ($marker['packages'] as $repo => $package) {
            $selected[$repo] = $package + ['path' => '/fixture/selected/'.$repo];
            foreach ($packages as &$ledger) {
                if ($ledger['name'] === $package['name']) {
                    unset($ledger['source']);
                    $ledger['version'] = $package['version'];
                    $ledger['dist'] = ['type' => 'path', 'url' => $selected[$repo]['path'], 'reference' => $package['commit']];
                }
            }
            unset($ledger);
        }
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            File::put($root.'/host/'.$file, json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        }
        $this->assertCount(2, Provenance::packages($root.'/host', $selected));
        File::append($root.'/host/vendor/particle-academy/fine-print/src/Render/Drawing.php', ' changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Chart-mail selected package bytes differ: particle-academy/fine-print.');
        Provenance::packages($root.'/host', $selected);
    }

    public static function settlementFaults(): array
    {
        $process = 'Chart-mail native process, queue or independent evidence is incomplete.';
        $loaded = 'Chart-mail operation code did not execute from its exact verified install.';

        return [
            'clean' => ['clean', null],
            'loaded-only' => ['loaded-only', $loaded],
            'wrong-commit' => ['wrong-commit', $loaded],
            'wrong-file' => ['wrong-file', $loaded],
            'nonce' => ['nonce', 'Chart-mail case belongs to a different queued run.'],
            'worker' => ['worker', $process],
            'process-exit' => ['process-exit', $process],
            'exit' => ['exit', $process],
            'reported-exit' => ['reported-exit', $process],
        ];
    }

    #[DataProvider('settlementFaults')]
    public function test_settlement_binds_native_processes_nonces_and_both_loaded_operation_files(string $fault, ?string $message): void
    {
        [$root, $marker] = $this->host();
        $dir = $root.'/capture';
        $result = ChartMailEvidence::write($dir);
        $result['nonce'] = str_repeat('c', 48);
        foreach ($result['cases'] as &$case) {
            $case['nonce'] = $result['nonce'];
            $case['loaded'] = [];
            foreach ($marker['packages'] as $repo => $package) {
                $file = array_key_first($package['files']);
                $case['loaded'][$repo] = ['commit' => $package['commit'], 'file' => $file, 'sha256' => $package['files'][$file]];
            }
        }
        unset($case);
        match ($fault) {
            'loaded-only' => $result['cases']['chart']['loaded'] = [],
            'wrong-commit' => $result['cases']['chart']['loaded']['fine-print']['commit'] = str_repeat('d', 40),
            'wrong-file' => $result['cases']['chart']['loaded']['fine-print']['file'] = 'src/ServiceProvider.php',
            'nonce' => $result['cases']['gauge']['nonce'] = 'other',
            default => null,
        };
        $exit = ['exit' => $fault === 'exit' ? 3 : 0, 'processes' => ['produce' => ['pid' => 101, 'exit' => 0],
            'work' => ['pid' => $fault === 'worker' ? 404 : 202, 'exit' => $fault === 'process-exit' ? 3 : 0]]];
        File::put($dir.'/chart-mail-result.json', json_encode($result, JSON_THROW_ON_ERROR));
        File::put($dir.'/chart-mail-job.json', json_encode(['nonce' => str_repeat('c', 48)], JSON_THROW_ON_ERROR));
        File::put($dir.'/chart-mail-exit.json', json_encode($exit, JSON_THROW_ON_ERROR));
        $failure = null;
        $used = null;
        try {
            $used = ChartMailUsage::collect(['project_dir' => $root.'/host', 'run_dir' => $dir, 'driver_exit' => $fault === 'reported-exit' ? 9 : 0]);
        } catch (RuntimeException $error) {
            $failure = $error;
        }
        if ($fault === 'clean') {
            $this->assertNull($failure, $failure?->getMessage() ?? '');
            $this->assertSame(['fancy-cms', 'fine-print'], array_column($used, 'repo'));
            $this->assertSame([str_repeat('a', 40), str_repeat('b', 40)], array_column($used, 'reference'));
        } else {
            $this->assertInstanceOf(RuntimeException::class, $failure, 'Settlement accepted fault: '.$fault);
            $this->assertSame($message, $failure->getMessage());
        }
    }

    public function test_a_loaded_operation_class_outside_the_verified_package_is_refused_in_a_real_process(): void
    {
        [$root] = $this->host();
        File::put($root.'/outside.php', '<?php namespace FancyCms\Charts; final class ChartImage {}');
        $code = 'require '.var_export(ChartMailHost::overlay().'/Provenance.php', true).'; require '.var_export($root.'/outside.php', true).';'
            .'try { \LabChartMail\Provenance::loaded('.var_export($root.'/host', true).', false); }'
            .'catch (\RuntimeException $error) { echo $error->getMessage(); exit(2); }';
        $process = new Process([PHP_BINARY, '-r', $code], $root,
            KitProcessEnv::make($root.'/unused.sqlite'), null, 20);
        $process->run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('Chart-mail loaded operation came from outside the verified package bytes.', $process->getOutput());
    }
}
