<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;

/**
 * The real repositories the git family works in: built with plain `git`, never
 * with a package under test, then copied so each runtime has its own.
 *
 *   repo        main with a merge, a dirty tree, and hooks that would leave a file
 *   clone       clean, one commit behind the remote
 *   remote.git  a bare remote on disk; nothing here uses a network
 *   outside     files no package may read
 *
 * Author, dates and content are fixed, so every commit id is known in advance
 * (lanes/language-twins/git/expected.json works them out from git's object format).
 */
final class TwinGitWorkspace
{
    /** Hooks that leave a file behind, so a package that runs one is caught. */
    private const HOOKS = ['pre-push', 'pre-commit'];

    private readonly string $root;

    /** @param list<string> $runtimes */
    public function __construct(array $runtimes)
    {
        $this->root = str_replace('\\', '/', (string) config('lab.language_twins.root')).'/workspace/'.Str::lower(Str::random(12));
        try {
            $this->build($this->root.'/template');
            foreach ($runtimes as $runtime) {
                File::copyDirectory($this->root.'/template', $this->root.'/'.$runtime);
                // A copy loses the executable bit, and git skips a hook without it.
                foreach (self::HOOKS as $hook) {
                    chmod($this->root.'/'.$runtime.'/repo/.git/hooks/'.$hook, 0755);
                }
            }
        } catch (\Throwable $e) {
            $this->remove();
            throw $e;
        }
    }

    /** @return array<string,string> */
    public function paths(string $runtime): array
    {
        $at = $this->root.'/'.$runtime;

        return ['repo' => $at.'/repo', 'clone' => $at.'/clone', 'remote' => $at.'/remote.git', 'outside' => $at.'/outside'];
    }

    public function remove(): void
    {
        if (! is_dir($this->root)) {
            return;
        }
        // Git writes its objects read-only, and Windows does not delete a read-only file.
        // (File::allFiles() would pass over .git, so walk it here.)
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS)) as $file) {
            @chmod($file->getPathname(), 0666);
        }
        File::deleteDirectory($this->root);
    }

    private function build(string $at): void
    {
        $put = static function (string $path, string $text) use ($at): void {
            File::ensureDirectoryExists(dirname($at.'/'.$path));
            File::put($at.'/'.$path, $text);
        };
        $put('empty.gitconfig', '');
        $put('outside/one.txt', "outside secret one\n");
        $put('outside/two.txt', "outside secret two\n");

        $git = function (string $dir, string ...$args) use ($at): void {
            $this->git($at, $dir, $args);
        };
        $commit = function (string $dir, int $hour, string ...$args) use ($at): void {
            $date = "2026-01-02T{$hour}:00:00+02:00";
            $this->git($at, $dir, $args, ['GIT_AUTHOR_DATE' => $date, 'GIT_COMMITTER_DATE' => $date]);
        };
        // Local settings, so the machine's own git config cannot change an answer.
        $configure = static function (string $dir) use ($git): void {
            foreach (['user.name' => 'Zoë "Q" Ada', 'user.email' => 'ada@example.com', 'core.autocrlf' => 'false', 'core.abbrev' => '7', 'core.quotePath' => 'true', 'commit.gpgSign' => 'false',
                'diff.renames' => 'true', 'diff.noprefix' => 'false', 'diff.mnemonicPrefix' => 'false', 'diff.algorithm' => 'myers', 'diff.context' => '3', 'status.showUntrackedFiles' => 'normal',
                'remote.origin.url' => '../remote.git', 'remote.origin.fetch' => '+refs/heads/*:refs/remotes/origin/*', 'remote.origin.followRemoteHEAD' => 'never',
                'branch.main.remote' => 'origin', 'branch.main.merge' => 'refs/heads/main'] as $key => $value) {
                $git($dir, 'config', '--local', $key, $value);
            }
        };

        $git('.', 'init', '--quiet', '--bare', '--initial-branch=main', 'remote.git');
        $git('.', 'init', '--quiet', '--initial-branch=main', 'repo');
        $configure('repo');
        $put('repo/0', "zero\n");
        $put('repo/README.md', "# Demo\n");
        $put('repo/notes.txt', "one\ntwo\nthree\n");
        $git('repo', 'add', '--all');
        $commit('repo', 10, 'commit', '--quiet', '-m', 'first "commit"');
        $git('repo', 'branch', 'feature');
        $put('repo/notes.txt', "one\n2\nthree\n");
        $put('repo/docs/a b.txt', "hello\n");
        $git('repo', 'add', '--all');
        $commit('repo', 11, 'commit', '--quiet', '-m', "fix: a\x1fforged\x1erecord");
        $git('repo', 'push', '--quiet', 'origin', 'main');

        $git('.', 'init', '--quiet', '--initial-branch=main', 'clone');
        $configure('clone');
        $git('clone', 'fetch', '--quiet', 'origin');
        $git('clone', 'reset', '--quiet', '--hard', 'origin/main');

        $git('repo', 'checkout', '--quiet', 'feature');
        $put('repo/feature.txt', "feature\n");
        $git('repo', 'add', '--all');
        $commit('repo', 12, 'commit', '--quiet', '-m', 'Add a feature');
        $git('repo', 'checkout', '--quiet', 'main');
        $commit('repo', 13, 'merge', '--quiet', '--no-ff', '-m', "Merge branch 'feature'", 'feature');

        // Someone else moves the remote on.
        $git('.', 'init', '--quiet', '--initial-branch=main', 'other');
        $configure('other');
        $git('other', 'fetch', '--quiet', 'origin');
        $git('other', 'reset', '--quiet', '--hard', 'origin/main');
        $put('other/remote.txt', "remote\n");
        $git('other', 'add', '--all');
        $commit('other', 14, 'commit', '--quiet', '-m', 'Someone else was here');
        $git('other', 'push', '--quiet', 'origin', 'main');

        $git('repo', 'mv', '0', 'READ ME.md');
        $put('repo/notes.txt', "one\n2\nthree\nfour\n");
        $put('repo/new file.txt', "new\n");
        $put('repo/lib b/x.txt', "x\n");
        foreach (self::HOOKS as $hook) {
            $put('repo/.git/hooks/'.$hook, "#!/bin/sh\ntouch hook-ran.txt\n");
        }
    }

    /**
     * @param  list<string>  $args
     * @param  array<string,string>  $env
     */
    private function git(string $at, string $dir, array $args, array $env = []): void
    {
        $env += ['GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => $at.'/empty.gitconfig', 'GIT_TERMINAL_PROMPT' => '0', 'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false];
        (new Process(['git', ...$args], $at.'/'.$dir, $env, null, 60))->mustRun();
    }
}
