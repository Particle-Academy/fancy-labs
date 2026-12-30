<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\NativeUi\NativeFixture;
use App\Lab\NativeUi\NativePackages;
use App\Lab\NativeUi\NativeUsage;
use Illuminate\Support\Facades\File;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class NativeUiFixtureTest extends TestCase
{
    private string $root;

    private array $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/native-fixture-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->root.'/candidates');
        config(['lab.native_ui.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $tar = $this->root.'/candidates/native.tgz';
        $pack = NpmPackFixture::make($tar, NativePackages::NAME, '0.1.0', [
            'dist/index.js' => 'export const Button = true;', 'dist/index.cjs' => 'exports.Button = true;',
            'dist/index.d.ts' => 'export declare const Button: boolean;', 'dist/index.d.cts' => 'export declare const Button: boolean;',
            'README.md' => 'Native fixture',
        ], ['main' => './dist/index.cjs', 'module' => './dist/index.js']);
        $this->candidate = ['name' => NativePackages::NAME, 'version' => '0.1.0', 'ecosystem' => 'npm', 'kind' => 'fixture-tarball',
            'commit' => str_repeat('a', 40), 'tarball' => $tar, 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([NativePackages::REPO => $this->candidate]));
        $archive = new PharData($tar);
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile() && preg_match('#/package/(.+)$#', str_replace('\\', '/', $file->getPathname()), $match)) {
                $path = $this->root.'/app/node_modules/'.NativePackages::NAME.'/'.$match[1];
                File::ensureDirectoryExists(dirname($path));
                File::put($path, $file->getContent());
            }
        }
        $lock = ['packages' => ['node_modules/'.NativePackages::NAME => ['version' => '0.1.0', 'integrity' => $pack['integrity']]]];
        File::put($this->root.'/app/package-lock.json', json_encode($lock));
        File::put($this->root.'/app/node_modules/.package-lock.json', json_encode($lock));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_selected_packed_and_installed_bytes_agree(): void
    {
        $this->assertSame($this->candidate, NativeFixture::selected());
        $modules = NativeFixture::modules($this->root.'/app', $this->candidate);
        $this->assertCount(6, $modules);
        $this->assertSame(hash('sha256', 'exports.Button = true;'), $modules['dist/index.cjs']);
    }

    public function test_tampered_retained_artifact_is_refused(): void
    {
        File::append($this->candidate['tarball'], 'changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact packed');
        NativeFixture::selected();
    }

    public function test_a_changed_retained_artifact_record_is_refused(): void
    {
        $candidate = $this->candidate;
        $candidate['artifact']['sha256'] = str_repeat('0', 64);
        File::put($this->root.'/state.json', json_encode([NativePackages::REPO => $candidate]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retained native candidate artifact');
        NativeFixture::selected();
    }

    public function test_a_released_or_changed_installed_entry_is_refused(): void
    {
        File::put($this->root.'/app/node_modules/'.NativePackages::NAME.'/dist/index.cjs', 'exports.released = true;');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Installed native bytes differ');
        NativeFixture::modules($this->root.'/app', $this->candidate);
    }

    public function test_a_missing_packed_file_is_refused(): void
    {
        File::delete($this->root.'/app/node_modules/'.NativePackages::NAME.'/README.md');
        $this->expectException(RuntimeException::class);
        NativeFixture::modules($this->root.'/app', $this->candidate);
    }

    public function test_an_extra_file_is_refused(): void
    {
        File::put($this->root.'/app/node_modules/'.NativePackages::NAME.'/dist/extra.js', 'extra');
        $this->expectException(RuntimeException::class);
        NativeFixture::modules($this->root.'/app', $this->candidate);
    }

    public function test_a_lock_for_a_release_does_not_prove_candidate_bytes(): void
    {
        File::put($this->root.'/app/package-lock.json', '{}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('lock');
        NativeFixture::modules($this->root.'/app', $this->candidate);
    }

    public static function ledgers(): array
    {
        return [['package-lock.json'], ['node_modules/.package-lock.json']];
    }

    #[DataProvider('ledgers')]
    public function test_each_install_ledger_must_match_the_selected_integrity(string $ledger): void
    {
        File::put($this->root.'/app/'.$ledger, json_encode(['packages' => ['node_modules/'.NativePackages::NAME => ['version' => '0.1.0', 'integrity' => 'sha512-release']]]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('lock');
        NativeFixture::modules($this->root.'/app', $this->candidate);
    }

    public function test_an_installed_release_without_a_selected_artifact_refuses(): void
    {
        File::put($this->root.'/state.json', '{}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact packed');
        NativeFixture::selected();
    }

    public function test_both_platform_maps_must_contain_the_exact_esm_entry_once(): void
    {
        $modules = NativeFixture::modules($this->root.'/app', $this->candidate);
        foreach (['android', 'ios'] as $platform) {
            $dir = $this->root.'/app/out-'.$platform;
            File::ensureDirectoryExists($dir.'/_expo/static/js/'.$platform);
            File::put($dir.'/_expo/static/js/'.$platform.'/index.js', 'bundle');
            $map = ['sources' => ['../node_modules/'.NativePackages::NAME.'/dist/index.js'], 'sourcesContent' => ['export const Button = true;']];
            File::put($dir.'/index.js.map', json_encode($map));
            $this->assertSame($platform, NativeFixture::bundle($this->root.'/app', $platform, $modules)['platform']);
        }
        File::put($this->root.'/app/out-ios/index.js.map', json_encode(['sources' => ['../node_modules/'.NativePackages::NAME.'/dist/index.js'], 'sourcesContent' => ['released bytes']]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('selected native ESM');
        NativeFixture::bundle($this->root.'/app', 'ios', $modules);
    }

    public function test_a_loaded_commonjs_entry_from_elsewhere_is_refused_even_with_the_same_hash(): void
    {
        $modules = NativeFixture::modules($this->root.'/app', $this->candidate);
        File::put($this->root.'/released.cjs', 'exports.Button = true;');
        File::put($this->root.'/app/native-loaded.json', json_encode(['path' => $this->root.'/released.cjs', 'sha256' => $modules['dist/index.cjs']]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('different package entry');
        NativeFixture::loaded($this->root.'/app', $modules);
    }

    public function test_a_failed_lane_gets_no_native_credit(): void
    {
        $summary = $this->receipt();
        $summary['structural']['outcome'] = 'fail';
        $this->assertSame([], NativeUsage::collect($summary));
    }

    public function test_credit_rechecks_the_original_receipts_and_both_platform_bundles(): void
    {
        $summary = $this->receipt();
        $this->assertSame(str_repeat('a', 40), NativeUsage::collect($summary)[0]['reference']);
        $path = $this->root.'/app/out-ios/_expo/static/js/ios/index.js';
        File::put($path, 'changed compiled code');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bundle changed');
        NativeUsage::collect($summary);
    }

    public function test_a_failing_capture_cannot_be_labelled_as_a_pass(): void
    {
        $summary = $this->receipt();
        $summary['capture']['jest']['testResults'][0]['assertionResults'][0]['status'] = 'failed';
        // Change every supplied copy together: equality is not the judge.
        File::put($this->root.'/app/native-jest.json', json_encode($summary['capture']['jest']));
        $original = $summary;
        unset($original['structural']);
        File::put($this->root.'/run/native-result.json', json_encode($original));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('complete original');
        NativeUsage::collect($summary);
    }

    private function receipt(): array
    {
        $path = $this->root.'/app';
        $modules = NativeFixture::modules($path, $this->candidate);
        $host = [];
        foreach (File::allFiles(base_path('lanes/native-ui/host'), true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            File::copy($file->getPathname(), $path.'/'.$relative);
            $host[$relative] = hash_file('sha256', $file->getPathname());
        }
        $fixture = ['dir' => $path, 'candidate' => $this->candidate, 'modules' => $modules, 'host' => $host];
        $capture = NativeUiChecksTest::capture();
        $capture['loaded'] = ['path' => realpath($path.'/node_modules/'.NativePackages::NAME.'/dist/index.cjs'), 'sha256' => $modules['dist/index.cjs']];
        File::put($path.'/native-loaded.json', json_encode($capture['loaded']));
        File::put($path.'/native-jest.json', json_encode($capture['jest']));
        $bundles = [];
        foreach (['android', 'ios'] as $platform) {
            $out = $path.'/out-'.$platform;
            File::ensureDirectoryExists($out.'/_expo/static/js/'.$platform);
            File::put($out.'/_expo/static/js/'.$platform.'/index.js', 'bundle');
            File::put($out.'/index.js.map', json_encode(['sources' => ['../node_modules/'.NativePackages::NAME.'/dist/index.js'], 'sourcesContent' => ['export const Button = true;']]));
            $bundles[$platform] = NativeFixture::bundle($path, $platform, $modules);
        }
        $exits = array_fill_keys(['install', 'typecheck', 'android', 'ios', 'jest'], 0);
        foreach ($exits as $phase => $exit) {
            File::put($path.'/'.$phase.'-exit.json', json_encode(['exit' => $exit]));
        }
        File::ensureDirectoryExists($this->root.'/run');
        File::put($this->root.'/run/native-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/native-device.json', json_encode($capture['device']));
        $summary = ['native_fixture' => $fixture, 'run_dir' => $this->root.'/run', 'capture' => $capture, 'bundles' => $bundles, 'exits' => $exits];
        File::put($this->root.'/run/native-result.json', json_encode($summary));

        return $summary + ['structural' => ['outcome' => 'pass']];
    }
}
