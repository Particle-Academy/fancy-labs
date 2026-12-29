<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ChartMail\ChartMailHost;
use App\Lab\ChartMail\ChartMailUsage;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use Illuminate\Support\Facades\File;
use LabChartMail\Provenance;
use RuntimeException;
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

    public function test_both_ledgers_and_own_source_bytes_are_rechecked(): void
    {
        foreach (['installed', 'code', 'lock', 'candidate-marker', 'driver'] as $fault) {
            [$root] = $this->host();
            $this->assertCount(2, ChartMailHost::verify($root.'/host'));
            $file = match ($fault) {
                'installed' => '/host/vendor/composer/installed.json', 'code' => '/host/vendor/particle-academy/fine-print/src/Render/Drawing.php',
                'lock' => '/host/composer.lock', 'candidate-marker' => '/host/lab-candidates.json', 'driver' => '/host/app/ChartMail.php',
            };
            File::put($root.$file, '{}');
            try {
                ChartMailHost::verify($root.'/host');
                $this->fail('Tampering was accepted: '.$fault);
            } catch (RuntimeException $error) {
                $this->assertNotSame('', $error->getMessage());
            }
        }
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

    public function test_settlement_binds_native_processes_nonces_and_both_loaded_operation_files(): void
    {
        foreach (['clean', 'loaded-only', 'wrong-commit', 'wrong-file', 'nonce', 'worker', 'exit'] as $fault) {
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
                'worker' => $result['worker_pid'] = 404,
                default => null,
            };
            File::put($dir.'/chart-mail-result.json', json_encode($result, JSON_THROW_ON_ERROR));
            File::put($dir.'/chart-mail-job.json', json_encode(['nonce' => str_repeat('c', 48)], JSON_THROW_ON_ERROR));
            File::put($dir.'/chart-mail-exit.json', json_encode(['exit' => $fault === 'exit' ? 3 : 0,
                'processes' => ['produce' => ['pid' => 101, 'exit' => 0], 'work' => ['pid' => 202, 'exit' => 0]]], JSON_THROW_ON_ERROR));
            try {
                $used = ChartMailUsage::collect(['project_dir' => $root.'/host', 'run_dir' => $dir, 'driver_exit' => 0]);
                $this->assertSame('clean', $fault);
                $this->assertSame(['fancy-cms', 'fine-print'], array_column($used, 'repo'));
                $this->assertSame([str_repeat('a', 40), str_repeat('b', 40)], array_column($used, 'reference'));
            } catch (RuntimeException $error) {
                $this->assertNotSame('clean', $fault, $error->getMessage());
            }
        }
    }
}
