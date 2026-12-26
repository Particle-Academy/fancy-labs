<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\NpmPackFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/**
 * A fixture npm candidate whose repo commits no lockfile is still packed.
 *
 * job-board gitignores package-lock.json, and its own CI and publish workflow
 * build it with `npm install`. `npm ci` refuses outright without a lockfile, so
 * `lab:install-candidate job-board <sha>` failed before anything was packed
 * (measured 2026-11-19, the first laravel-jobs lane run). The kit site's
 * candidates already make this choice (KitSiteCandidates); fixture candidates
 * now make the same one.
 *
 * The tools are faked; each fake does to the clone what the real tool would.
 */
final class FixtureNpmCandidateWithoutLockfileTest extends TestCase
{
    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private string $packedIntegrity;

    private string $root;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/fixture-npm-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/lab-candidates.json', 'lab.laravel_jobs.root' => $this->root.'/laravel-jobs']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_repo_without_a_lockfile_is_built_with_npm_install_and_packed(): void
    {
        $this->fake(lockfile: false);

        $record = (new CandidateInstaller)->install('job-board', self::SHA);

        $this->assertContains('npm install --no-audit --no-fund', $this->commands);
        $this->assertNotContains('npm ci --no-audit --no-fund', $this->commands);
        $this->assertSame('@particle-academy/job-board', $record['name']);
        $this->assertSame('isolated-npm', (new CandidateInstaller)->state()['job-board']['kind']);
        $this->assertSame($this->packedIntegrity, (new CandidateInstaller)->state()['job-board']['integrity']);
    }

    public function test_a_repo_with_a_lockfile_is_still_built_with_npm_ci(): void
    {
        $this->fake(lockfile: true);

        (new CandidateInstaller)->install('job-board', self::SHA);

        $this->assertContains('npm ci --no-audit --no-fund', $this->commands);
        $this->assertNotContains('npm install --no-audit --no-fund', $this->commands);
    }

    private function fake(bool $lockfile): void
    {
        $this->commands = [];
        Process::fake(function (PendingProcess $process) use ($lockfile) {
            $cmd = array_values(array_map('strval', (array) $process->command));
            $joined = implode(' ', $cmd);
            $this->commands[] = $joined;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }

            if (in_array('--version', $cmd, true)) {
                return Process::result("11.19.1\n");
            }

            if (in_array('fetch', $cmd, true)) {
                $dir = (string) $process->path;
                File::ensureDirectoryExists($dir);
                File::put($dir.'/package.json', json_encode(['name' => '@particle-academy/job-board', 'version' => '0.5.0']));
                if ($lockfile) {
                    File::put($dir.'/package-lock.json', '{"lockfileVersion":3}');
                }
            }
            if (str_contains($joined, 'rev-parse HEAD')) {
                return Process::result(self::SHA."\n");
            }
            if (str_starts_with($joined, 'npm ci') && ! $lockfile) {
                return Process::result('', 'npm error The `npm ci` command can only install with an existing package-lock.json', 1);
            }
            if (str_starts_with($joined, 'npm pack --json')) {
                $dest = $cmd[array_search('--pack-destination', $cmd, true) + 1];
                $pack = NpmPackFixture::make($dest.'/particle-academy-job-board-0.5.0.tgz', '@particle-academy/job-board', '0.5.0');
                $this->packedIntegrity = $pack['integrity'];

                return Process::result(json_encode([$pack])."\n");
            }
            if (str_contains($joined, '--ignore-scripts')) {
                // The isolated runtime install: npm writes its hidden lockfile.
                $runtime = (string) $process->path;
                File::ensureDirectoryExists($runtime.'/node_modules/@particle-academy/job-board');
                File::put($runtime.'/node_modules/@particle-academy/job-board/package.json', json_encode(['name' => '@particle-academy/job-board', 'version' => '0.5.0']));
                File::put($runtime.'/node_modules/.package-lock.json', json_encode(['packages' => [
                    'node_modules/@particle-academy/job-board' => ['version' => '0.5.0', 'integrity' => $this->packedIntegrity],
                ]]));
            }

            return Process::result('');
        });
    }
}
