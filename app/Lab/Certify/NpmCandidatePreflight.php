<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\NpmCandidateEntries;
use App\Lab\ScriptFreeNpmPack;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Verify a Git candidate's declared entry files without running lifecycle scripts. */
final class NpmCandidatePreflight
{
    public static function check(string $base, string $repo, string $commit, string $name): void
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $repo) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $commit) !== 1) {
            throw new RuntimeException('The npm candidate preflight needs a repository and full commit.');
        }
        $parent = $base.'/storage/app/npm-candidate-preflight';
        File::ensureDirectoryExists($parent);
        $safe = new SafePaths($base);
        if ($safe->contained($parent) === null) {
            throw new RuntimeException('The npm candidate preflight leaves the lab root.');
        }
        $root = $parent.'/check-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($root);
        $environment = KitProcessEnv::make($root.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']);
        $run = static function (array $command, string $cwd, array $extra = []) use ($environment): string {
            $result = Process::path($cwd)->env(array_replace($environment, $extra))->timeout((int) config('lab.kit_site.build_timeout'))->run($command);
            if (! $result->successful()) {
                $tail = max(1, (int) config('lab.kit_site.server_error_tail_chars'));
                throw new RuntimeException('npm candidate preflight failed: '.trim(substr($result->errorOutput() ?: $result->output(), -$tail)));
            }

            return $result->output();
        };
        try {
            $npm = (string) config('lab.kit_site.npm');
            ScriptFreeNpmPack::assertSupported($npm, fn (array $command): string => $run($command, $root));
            $git = new CertificateGit($root.'/source');
            $git->initialise($run);
            $run($git->command(['remote', 'add', '--', 'origin', 'https://github.com/Particle-Academy/'.$repo.'.git']), $git->root(), $git->environment());
            // A disposable entry check needs only this commit, not every
            // branch and tag or another retained copy of the package history.
            $run($git->command(['fetch', '--quiet', '--depth=1', '--no-tags', 'origin', $commit]), $git->root(), $git->environment());
            File::ensureDirectoryExists($git->root().'/.git/info');
            File::put($git->root().'/.git/info/attributes', "* -text\n");
            $run($git->command(['checkout', '--quiet', '--detach', $commit]), $git->root(), $git->environment());
            if (strtolower(trim($run($git->command(['rev-parse', 'HEAD']), $git->root(), $git->environment()))) !== $commit) {
                throw new RuntimeException('The npm candidate preflight clone does not hold the requested commit.');
            }
            $packed = ScriptFreeNpmPack::run($npm, $root, fn (array $command): string => $run($command, $git->root()));
            if (! is_array($packed) || count($packed) !== 1 || ! is_array($packed[0])) {
                throw new RuntimeException('npm candidate preflight did not pack exactly one package.');
            }
            NpmCandidateEntries::assertPacked($root, $packed[0], $name);
        } finally {
            $removed = $safe->delete($root);
            if (! $removed['ok']) {
                throw new RuntimeException('Could not clean the private npm candidate preflight: '.$removed['error']);
            }
        }
    }
}
