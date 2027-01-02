<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\PythonSourceFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/**
 * `lab:install-candidate` puts an unreleased commit in front of the lanes, and
 * refuses unless the lab then really holds that commit.
 *
 * The package managers are faked; each fake does to the fixture lockfiles what
 * the real tool would, so the read-back is tested against real files. Nothing
 * here touches the lab's own composer.json, package.json or venv.
 */
final class LabInstallCandidateTest extends TestCase
{
    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private string $base;

    /** @var list<list<string>|string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = storage_path('framework/testing/candidate-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->base.'/vendor/composer');
        File::ensureDirectoryExists($this->base.'/lanes/python');
        File::ensureDirectoryExists($this->base.'/lanes/rust');
        File::ensureDirectoryExists($this->base.'/venv/Lib/site-packages');
        File::ensureDirectoryExists($this->base.'/venv/Scripts');
        File::put($this->base.'/venv/Scripts/python.exe', 'Fixture only: not executed.');

        File::put($this->base.'/composer.json', json_encode(['require' => ['particle-academy/holy-sheet' => '>=2.1 <3.0']]));
        $this->installedComposer('v2.10.0', '86bf6c5abac058aff4af153617c6aad01a2527d0');
        File::put($this->base.'/package.json', json_encode(['dependencies' => ['@particle-academy/holy-sheet' => '>=2.10.1 <3.0']]));
        $this->npmLock('https://registry.npmjs.org/@particle-academy/holy-sheet/-/holy-sheet-2.14.2.tgz');
        File::put($this->base.'/lanes/python/requirements.txt', "fancy-holy-sheet==0.9.1\nfancy-flow==0.29.0\n");
        File::put($this->base.'/lanes/rust/Cargo.toml', "[dependencies]\nfancy-flow = { git = \"https://github.com/Particle-Academy/fancy-flow-rs\", rev = \"8f247736ba0477b30a67cc7cd893ac570590de44\" }\n");
        $this->cargoLock('8f247736ba0477b30a67cc7cd893ac570590de44');

        config(['lab.certify.candidates' => $this->base.'/candidates.json',
            'lab.lanes.npm_candidates' => $this->base.'/lane-candidates', 'lab.lanes.python_venv' => $this->base.'/venv']);
        $this->app->instance(CandidateInstaller::class, new CandidateInstaller($this->base));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_a_legacy_shared_npm_candidate_cannot_be_replaced_without_exact_restore_history(): void
    {
        $this->fake(fn () => null);
        File::put($this->base.'/candidates.json', json_encode(['holy-sheet-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/holy-sheet', 'commit' => self::SHA, 'original' => '>=2.10.1 <3.0']]));
        $state = File::get($this->base.'/candidates.json');
        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet-js', 'commit' => str_repeat('b', 40)])
            ->expectsOutputToContain('Cannot verify an exact restore')->assertFailed();
        $this->assertSame($state, File::get($this->base.'/candidates.json'));
        $this->assertSame([], $this->commands);
    }

    public function test_a_legacy_shared_npm_restore_refuses_instead_of_resolving_a_range(): void
    {
        $this->fake(fn () => null);
        File::put($this->base.'/candidates.json', json_encode(['holy-sheet-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/holy-sheet', 'commit' => self::SHA, 'original' => '>=2.10.1 <3.0']]));
        $state = File::get($this->base.'/candidates.json');
        $manifest = File::get($this->base.'/package.json');
        $lock = File::get($this->base.'/package-lock.json');
        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet-js', '--restore' => true])
            ->expectsOutputToContain('Cannot verify restore history')->assertFailed();
        $this->assertSame($state, File::get($this->base.'/candidates.json'));
        $this->assertSame($manifest, File::get($this->base.'/package.json'));
        $this->assertSame($lock, File::get($this->base.'/package-lock.json'));
        $this->assertSame([], $this->commands);
    }

    public function test_it_refuses_when_the_lab_does_not_end_up_holding_the_commit(): void
    {
        // The package manager "succeeds" and leaves the registry release in place.
        $this->fake(fn () => null);

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet-js', 'commit' => self::SHA])
            ->expectsOutputToContain('but the clone holds')
            ->assertFailed();
    }

    public function test_a_composer_candidate_keeps_the_version_ranges_satisfied_with_an_inline_alias(): void
    {
        $this->fake(fn (array $cmd) => in_array('require', $cmd, true) ? $this->installedComposer('dev-main', self::SHA) : null);

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet', 'commit' => strtoupper(self::SHA)])->assertSuccessful();

        $this->assertContains('particle-academy/holy-sheet:dev-main#'.self::SHA.' as 2.10.0', $this->commands[0]);
        $this->assertSame('>=2.1 <3.0', json_decode((string) file_get_contents($this->base.'/candidates.json'), true)['holy-sheet']['original']);
    }

    public function test_a_candidate_records_its_source_branch_and_the_version_it_stands_in_for(): void
    {
        // The sites lanes read these back as a candidate snapshot's provenance (SiteGuideVersion::installed).
        $this->fake(fn (array $cmd) => in_array('require', $cmd, true) ? $this->installedComposer('dev-main', self::SHA) : null);

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet', 'commit' => self::SHA])->assertSuccessful();

        $entry = json_decode((string) file_get_contents($this->base.'/candidates.json'), true)['holy-sheet'];
        $this->assertSame(['github', 'main', '2.10.0'], [$entry['source'], $entry['branch'], $entry['as']]);
    }

    public function test_a_composer_candidate_on_another_branch_with_an_explicit_alias(): void
    {
        $this->fake(fn (array $cmd) => in_array('require', $cmd, true) ? $this->installedComposer('dev-next', self::SHA) : null);

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet', 'commit' => self::SHA, '--branch' => 'next', '--as' => '3.0.0'])->assertSuccessful();
        $this->assertContains('particle-academy/holy-sheet:dev-next#'.self::SHA.' as 3.0.0', $this->commands[0]);
    }

    public function test_a_crates_candidate_moves_the_cargo_pin_and_rebuilds(): void
    {
        $this->fake(fn (array $cmd) => in_array('update', $cmd, true) ? $this->cargoLock(self::SHA) : null);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-rs', 'commit' => self::SHA])->assertSuccessful();

        $this->assertStringContainsString('rev = "'.self::SHA.'"', (string) file_get_contents($this->base.'/lanes/rust/Cargo.toml'));
        $this->assertSame(['update', '-p', 'fancy-flow'], array_slice($this->commands[0], 1));
        $this->assertSame('build', $this->commands[1][1]);

        $this->fake(fn (array $cmd) => in_array('update', $cmd, true) ? $this->cargoLock('8f247736ba0477b30a67cc7cd893ac570590de44') : null);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-rs', '--restore' => true])->assertSuccessful();
        $this->assertStringContainsString('rev = "8f247736ba0477b30a67cc7cd893ac570590de44"', (string) file_get_contents($this->base.'/lanes/rust/Cargo.toml'));
    }

    public function test_a_pypi_candidate_is_pip_installed_from_git_and_read_back_from_direct_url(): void
    {
        $this->fake(fn (array $cmd) => in_array('-c', $cmd, true) ? json_encode(['commit' => self::SHA]) : null);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA])->assertSuccessful();

        $pip = current(array_filter($this->commands, static fn (array $command): bool => in_array('pip', $command, true)));
        $this->assertContains('fancy-flow @ git+https://github.com/Particle-Academy/fancy-flow-py@'.self::SHA, $pip);
        $this->assertSame('==0.29.0', json_decode((string) file_get_contents($this->base.'/candidates.json'), true)['fancy-flow-py']['original']);
    }

    /** An unreleased security fix must be testable before anybody can read it on GitHub. */
    public function test_a_local_pypi_candidate_is_installed_from_the_checkout_beside_the_lab(): void
    {
        File::ensureDirectoryExists($this->base.'/checkouts/fancy-flow-py');
        File::put($this->base.'/checkouts/fancy-flow-py/.git', 'gitdir: elsewhere');
        config(['lab.certify.local_repos' => $this->base.'/checkouts']);
        $this->fake(fn (array $cmd) => in_array('-c', $cmd, true) ? json_encode(['commit' => self::SHA]) : null);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA, '--source' => 'local'])
            ->expectsOutputToContain('from the local checkout')->assertSuccessful();

        $path = str_replace(DIRECTORY_SEPARATOR, '/', (string) realpath($this->base.'/checkouts/fancy-flow-py'));
        $url = 'file:///'.ltrim($path, '/');
        $pip = current(array_filter($this->commands, static fn (array $command): bool => in_array('pip', $command, true)));
        $this->assertContains('fancy-flow @ git+'.$url.'@'.self::SHA, $pip);
        $proofs = array_filter($this->commands, static fn (array $command): bool => str_contains(implode(' ', $command), 'verify_candidate_source.py'));
        $this->assertCount(2, $proofs);
        foreach ($proofs as $proof) {
            $this->assertSame($url, end($proof), 'The source proof must read the same checkout.');
        }
        $this->assertStringNotContainsString('github.com', json_encode($this->commands, JSON_UNESCAPED_SLASHES));
        $this->assertSame('local:'.$path, json_decode((string) file_get_contents($this->base.'/candidates.json'), true)['fancy-flow-py']['source']);
    }

    public function test_a_source_that_is_not_there_changes_nothing(): void
    {
        $this->fake(fn () => null);
        config(['lab.certify.local_repos' => $this->base.'/checkouts']);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA, '--source' => 'local'])
            ->expectsOutputToContain('no local checkout of fancy-flow-py')->assertFailed();
        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA, '--source' => 'elsewhere'])
            ->expectsOutputToContain('--source is github or local')->assertFailed();
        $this->assertSame([], $this->commands);
        $this->assertFileDoesNotExist($this->base.'/candidates.json');
    }

    /**
     * A candidate on the same version as the installed release is a no-op to
     * pip unless it is forced: pip prepares the git checkout, sees the version
     * it already has, and installs nothing. The read-back then refuses, so
     * fancy-flow-py's for_each fix (still 0.30.1 on its branch) could not be
     * benchmarked at all. The fake behaves as pip does.
     */
    public function test_a_same_version_pypi_candidate_is_force_reinstalled_and_read_back(): void
    {
        $installed = ['version' => '0.29.0', 'commit' => null];
        $this->fakePip($installed);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA])->assertSuccessful();

        $this->assertSame(self::SHA, $installed['commit'], 'The candidate is not what the lane now runs.');
        $pip = current(array_filter($this->commands, static fn (array $command): bool => in_array('pip', $command, true)));
        $this->assertContains('--force-reinstall', $pip);
        $this->assertContains('--no-deps', $pip);
    }

    /**
     * Restore uses the exact captured release, including its metadata, rather
     * than asking pip to resolve the same version again.
     */
    public function test_restoring_a_same_version_pypi_candidate_puts_the_exact_release_bytes_back(): void
    {
        $installed = ['version' => '0.29.0', 'commit' => null];
        $this->fakePip($installed);
        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', 'commit' => self::SHA])->assertSuccessful();
        $this->assertSame(self::SHA, $installed['commit']);
        $calls = count($this->commands);

        $this->artisan('lab:install-candidate', ['package' => 'fancy-flow-py', '--restore' => true])->assertSuccessful();

        $restored = json_decode(File::get($this->base.'/venv/installed-commit.json'), true);
        $this->assertNull($restored['commit'], 'Restore left candidate metadata installed.');
        $this->assertSame($calls, count($this->commands), 'An exact restore must not invoke pip.');
        $this->assertSame(['version' => '0.29.0', 'commit' => null], $restored);
    }

    /**
     * pip as it behaves for `fancy-flow`: every candidate and the release are
     * version 0.29.0 here, so a plain install of either changes nothing, and
     * `--force-reinstall` replaces what is there. The read-back (`-c`) reports
     * the commit of whatever is installed.
     *
     * @param  array{version: string, commit: ?string}  $installed
     */
    private function fakePip(array &$installed): void
    {
        $this->commands = [];
        File::put($this->base.'/venv/installed-commit.json', json_encode($installed));
        Process::fake(function (PendingProcess $process) use (&$installed) {
            $cmd = array_values(array_map('strval', (array) $process->command));
            $this->commands[] = $cmd;
            if (($proof = PythonSourceFixture::response($process)) !== null) {
                return $proof;
            }
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }

            if (in_array('-c', $cmd, true)) {
                return Process::result(File::get($this->base.'/venv/installed-commit.json'));
            }
            if (in_array('pip', $cmd, true)) {
                $requirement = (string) end($cmd);
                $forced = in_array('--force-reinstall', $cmd, true);
                // Same version either way, so only a forced install changes anything.
                if (preg_match('/@([a-f0-9]{40})$/', $requirement, $m) === 1 && $forced) {
                    $installed['commit'] = $m[1];
                } elseif ($requirement === 'fancy-flow==0.29.0' && $forced) {
                    $installed['commit'] = null;
                }
                File::put($this->base.'/venv/installed-commit.json', json_encode($installed));
            }

            return Process::result('');
        });
    }

    public function test_a_package_the_lab_does_not_load_is_refused(): void
    {
        $this->fake(fn () => null);

        $this->artisan('lab:install-candidate', ['package' => 'laravel-fms', 'commit' => self::SHA])
            ->expectsOutputToContain('not a package the lab installs')
            ->assertFailed();
        $this->assertSame([], $this->commands);
    }

    public function test_an_abbreviated_commit_is_refused_before_anything_runs(): void
    {
        $this->fake(fn () => null);

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet-js', 'commit' => 'abc1234'])->assertFailed();
        $this->assertSame([], $this->commands);
    }

    public function test_a_failing_package_manager_is_reported_and_nothing_is_recorded(): void
    {
        Process::fake(fn (PendingProcess $process) => in_array('--version', (array) $process->command, true)
            ? Process::result("11.19.1\n")
            : Process::result('', 'fatal: reference is not a tree', 1));

        $this->artisan('lab:install-candidate', ['package' => 'holy-sheet-js', 'commit' => self::SHA])
            ->expectsOutputToContain('git clone failed: fatal: reference is not a tree')
            ->assertFailed();
        $this->assertFileDoesNotExist($this->base.'/candidates.json');
    }

    // ------------------------------------------------------------------ helpers

    /** @param callable(list<string>): ?string $effect run for each command; returns stdout */
    private function fake(callable $effect): void
    {
        $this->commands = [];
        Process::fake(function (PendingProcess $process) use ($effect) {
            $cmd = array_values(array_map('strval', (array) $process->command));
            $this->commands[] = $cmd;
            if (($proof = PythonSourceFixture::response($process)) !== null) {
                return $proof;
            }
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }

            if (in_array('--version', $cmd, true)) {
                return Process::result("11.19.1\n");
            }

            return Process::result((string) ($effect($cmd) ?? ''));
        });
    }

    private function installedComposer(string $version, string $reference): ?string
    {
        File::put($this->base.'/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'particle-academy/holy-sheet', 'version' => $version,
            'source' => ['type' => 'git', 'url' => 'https://github.com/Particle-Academy/holy-sheet.git', 'reference' => $reference],
        ]]]));

        return null;
    }

    private function npmLock(string $resolved): ?string
    {
        File::put($this->base.'/package-lock.json', json_encode(['packages' => [
            'node_modules/@particle-academy/holy-sheet' => ['version' => '2.15.0', 'resolved' => $resolved],
        ]]));

        return null;
    }

    private function cargoLock(string $sha): ?string
    {
        File::put($this->base.'/lanes/rust/Cargo.lock', "[[package]]\nname = \"fancy-flow\"\nversion = \"0.1.0\"\nsource = \"git+https://github.com/Particle-Academy/fancy-flow-rs?rev={$sha}#{$sha}\"\n");

        return null;
    }
}
