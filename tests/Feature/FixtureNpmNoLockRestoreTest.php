<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/** No source lockfile: a fresh build may differ, but restoring retained bytes must not rebuild. */
final class FixtureNpmNoLockRestoreTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $root;

    private string $base;

    private string $name;

    private array $commands = [];

    private array $sources = [];

    private array $packs = [];

    private bool $failBuild = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/npm-no-lock-'.bin2hex(random_bytes(5)));
        $this->base = $this->root.'/lab';
        File::ensureDirectoryExists($this->base.'/node_modules/shared-baseline');
        File::put($this->base.'/node_modules/shared-baseline/index.js', 'shared baseline must remain exact');
        File::put($this->base.'/package-lock.json', '{"baseline":true}');
        config([
            'lab.certify.candidates' => $this->root.'/state.json',
            'lab.sidecar.root' => $this->root.'/sidecar',
            'lab.laravel_jobs.root' => $this->root.'/laravel-jobs',
        ]);
        File::put($this->root.'/state.json', '{}');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function fixtures(): array
    {
        return [
            'existing_service_token' => ['fancy-service-token-js', '@particle-academy/fancy-service-token'],
            'new_job_board' => ['job-board', '@particle-academy/job-board'],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_restore_selects_the_exact_prior_entry_and_all_resolved_bytes_without_npm(string $repo, string $name): void
    {
        $installer = $this->installer($name);
        $shared = $this->files($this->base);
        $installer->install($repo, self::A);
        $a = $installer->state()[$repo];
        $stateA = File::get($this->root.'/state.json');
        $bytesA = $this->files($a['path']);
        $installer->install($repo, self::B);
        $b = $installer->state()[$repo];
        $bytesB = $this->files($b['path']);
        $this->assertSame(basename($a['tarball']), basename($b['tarball']), 'Same version and tarball filename must not overwrite A.');
        $this->assertNotSame($a['path'], $b['path']);
        $this->assertNotSame($bytesA, $bytesB, 'Independent dependency resolutions must be distinguishable.');
        $commands = $this->commands;

        $installer->restore($repo);

        $this->assertSame($a, $installer->state()[$repo]);
        $this->assertSame($stateA, File::get($this->root.'/state.json'));
        $this->assertSame($bytesA, $this->files($a['path']));
        $this->assertSame($bytesB, $this->files($b['path']), 'B is retained too.');
        $this->assertSame($shared, $this->files($this->base));
        $this->assertSame($commands, $this->commands, 'Restore must make no package-manager or git calls.');
    }

    #[DataProvider('fixtures')]
    public function test_changed_prior_dependency_refuses_without_changing_state_or_either_tree(string $repo, string $name): void
    {
        $this->refusesChangedPredecessor($repo, $name, false);
    }

    #[DataProvider('fixtures')]
    public function test_missing_prior_tarball_refuses_without_changing_state_or_either_tree(string $repo, string $name): void
    {
        $this->refusesChangedPredecessor($repo, $name, true);
    }

    #[DataProvider('fixtures')]
    public function test_failed_next_build_keeps_the_exact_previous_candidate_and_shared_bytes(string $repo, string $name): void
    {
        $installer = $this->installer($name);
        $shared = $this->files($this->base);
        $installer->install($repo, self::A);
        $a = $installer->state()[$repo];
        $state = File::get($this->root.'/state.json');
        $bytes = $this->files($a['path']);
        $this->failBuild = true;
        try {
            $installer->install($repo, self::B);
            $this->fail('The deliberately failed build was reported installed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('deliberate build failure', $e->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($bytes, $this->files($a['path']));
        $this->assertSame($shared, $this->files($this->base));
    }

    private function refusesChangedPredecessor(string $repo, string $name, bool $missing): void
    {
        $installer = $this->installer($name);
        $installer->install($repo, self::A);
        $a = $installer->state()[$repo];
        $installer->install($repo, self::B);
        $b = $installer->state()[$repo];
        if ($missing) {
            File::delete($a['tarball']);
        } else {
            File::put($a['path'].'/runtime/node_modules/fixture-peer/index.js', 'changed by another owner');
        }
        $state = File::get($this->root.'/state.json');
        $bytesA = $this->files($a['path']);
        $bytesB = $this->files($b['path']);
        $shared = $this->files($this->base);
        $commands = $this->commands;
        try {
            $installer->restore($repo);
            $this->fail('Changed or missing predecessor bytes must refuse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot verify', $e->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($bytesA, $this->files($a['path']));
        $this->assertSame($bytesB, $this->files($b['path']));
        $this->assertSame($shared, $this->files($this->base));
        $this->assertSame($commands, $this->commands);
    }

    /** Independent hashes of every actual file, including hidden and generated lockfiles. */
    private function files(string $root): array
    {
        $out = [];
        foreach (File::allFiles($root, true) as $file) {
            $out[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($out);

        return $out;
    }

    private function installer(string $name): CandidateInstaller
    {
        $this->name = $name;
        Process::fake(function (PendingProcess $process) {
            $cmd = array_values((array) $process->command);
            $this->commands[] = $cmd;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $cwd = str_replace('\\', '/', (string) $process->path);
            if (in_array('--version', $cmd, true)) {
                return Process::result("11.19.1\n");
            }
            if (in_array('fetch', $cmd, true)) {
                $dir = str_replace('\\', '/', (string) $process->path);
                File::ensureDirectoryExists($dir);
                File::put($dir.'/package.json', json_encode(['name' => $this->name, 'version' => '1.0.0']));

                return Process::result('');
            }
            if (in_array('checkout', $cmd, true)) {
                $this->sources[$cwd] = (string) end($cmd);

                return Process::result('');
            }
            if (in_array('rev-parse', $cmd, true)) {
                return Process::result($this->sources[$cwd]);
            }
            if (in_array('ci', $cmd, true)) {
                return Process::result('', 'npm ci requires a source lockfile', 1);
            }
            if (in_array('install', $cmd, true) && ! in_array('--ignore-scripts', $cmd, true)) {
                $this->assertArrayHasKey($cwd, $this->sources);
                File::put($cwd.'/package-lock.json', json_encode(['resolved-build-tool' => $this->sources[$cwd]]));

                return Process::result('');
            }
            if (in_array('build', $cmd, true)) {
                return $this->failBuild ? Process::result('', 'deliberate build failure', 1) : Process::result('');
            }
            if (in_array('pack', $cmd, true)) {
                $dest = $cmd[array_search('--pack-destination', $cmd, true) + 1];
                $file = $dest.'/same-package-1.0.0.tgz';
                $commit = $this->sources[$cwd];
                $pack = NpmPackFixture::make($file, $this->name, '1.0.0', ['candidate.txt' => 'packed candidate '.$commit]);
                $integrity = $pack['integrity'];
                $this->packs[str_replace('\\', '/', $file)] = ['commit' => $commit, 'integrity' => $integrity];

                return Process::result(json_encode([$pack]));
            }
            if (in_array('install', $cmd, true) && in_array('--ignore-scripts', $cmd, true)) {
                $this->assertNotSame(str_replace('\\', '/', $this->base), $cwd);
                $pack = $this->packs[str_replace('\\', '/', (string) end($cmd))];
                File::ensureDirectoryExists($cwd.'/node_modules/'.$this->name);
                File::ensureDirectoryExists($cwd.'/node_modules/fixture-peer');
                File::put($cwd.'/node_modules/'.$this->name.'/package.json', json_encode(['name' => $this->name, 'version' => '1.0.0']));
                File::put($cwd.'/node_modules/'.$this->name.'/index.js', 'candidate '.$pack['commit']);
                File::put($cwd.'/node_modules/fixture-peer/index.js', 'resolved dependency '.$pack['commit']);
                $lock = json_encode(['packages' => ['node_modules/'.$this->name => ['version' => '1.0.0', 'integrity' => $pack['integrity']],
                    'node_modules/fixture-peer' => ['version' => $pack['commit'] === self::A ? '1.1.0' : '1.2.0']]]);
                File::put($cwd.'/package-lock.json', $lock);
                File::put($cwd.'/node_modules/.package-lock.json', $lock);

                return Process::result('');
            }
            throw new RuntimeException('Unexpected test command: '.implode(' ', $cmd));
        });

        return new CandidateInstaller($this->base);
    }
}
