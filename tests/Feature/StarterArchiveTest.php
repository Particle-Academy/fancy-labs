<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\SourceGit;
use App\Lab\KitSite\StarterArchive;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The starter kit is archived and extracted into every host the lab builds
 * (kit site, sidecar, passkeys, cowork, agent chat, fun-lab). Since the
 * 2026-11 docs sweep its CLAUDE.md is a git symlink (mode 120000) to
 * CONTRIBUTING.md, and on Windows `tar -xf` could not create it ("Cannot
 * create symlink ... No such file or directory": the link comes before its
 * target), so every host build failed at "starter extract".
 *
 * A host never uses the starter's repo-level symlinks, so the archive leaves
 * every one of them out.
 */
final class StarterArchiveTest extends TestCase
{
    public function test_every_symlink_is_left_out_of_the_archive_and_it_extracts(): void
    {
        $repo = $this->repo(withSymlink: true);
        $into = dirname($repo).'/extracted';
        File::ensureDirectoryExists($into);

        // As the host builders do: git writes the archive into the host
        // directory, and tar reads it by a RELATIVE name (GNU tar reads a
        // `C:...` argument as a remote host).
        $this->run_(StarterArchive::command($repo, $this->headOf($repo), $into.'/starter.tar'), $repo);
        $listing = $this->run_(['tar', '-tf', 'starter.tar'], $into);

        $this->assertStringNotContainsString('CLAUDE.md', $listing);
        $this->assertStringContainsString('CONTRIBUTING.md', $listing);
        $this->assertStringContainsString('app.txt', $listing);

        $this->run_(['tar', '-xf', 'starter.tar'], $into);
        $this->assertFileExists($into.'/app.txt');
    }

    public function test_a_tree_with_no_symlink_is_archived_whole(): void
    {
        $repo = $this->repo(withSymlink: false);

        $command = StarterArchive::command($repo, $this->headOf($repo), $repo.'/../starter.tar');

        $target = new SourceGit($repo);
        $this->assertSame($target->command(['archive', '--format=tar', '-o', $repo.'/../starter.tar', $this->headOf($repo)]), $command);
        $this->assertSame($target->environment(), StarterArchive::environment($repo));
    }

    private function repo(bool $withSymlink): string
    {
        $root = storage_path('framework/testing/starter-archive-'.bin2hex(random_bytes(4)));
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        $repo = $root.'/repo';
        File::ensureDirectoryExists($repo);
        File::put($repo.'/app.txt', "app\n");
        File::put($repo.'/CONTRIBUTING.md', "notes\n");
        $this->run_(['git', 'init', '-q'], $repo);
        $this->run_(['git', 'add', 'app.txt', 'CONTRIBUTING.md'], $repo);
        if ($withSymlink) {
            // Plumbing, as the estate makes these links: MSYS `ln -s` copies.
            $hash = trim($this->run_(['git', 'hash-object', '-w', '--stdin'], $repo, 'CONTRIBUTING.md'));
            $this->run_(['git', 'update-index', '--add', '--cacheinfo', "120000,{$hash},CLAUDE.md"], $repo);
        }
        $this->run_(['git', '-c', 'user.name=lab', '-c', 'user.email=lab@example.com', 'commit', '-q', '-m', 'starter'], $repo);

        return $repo;
    }

    private function headOf(string $repo): string
    {
        return trim($this->run_(['git', 'rev-parse', 'HEAD'], $repo));
    }

    private function run_(array $command, string $cwd, ?string $input = null): string
    {
        $process = new Process($command, $cwd, null, $input);
        $process->run();
        $this->assertTrue($process->isSuccessful(), implode(' ', $command).': '.$process->getErrorOutput());

        return $process->getOutput();
    }
}
