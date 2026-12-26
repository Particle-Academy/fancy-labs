<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\SourceGit;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `git archive` command every host builder runs to put the starter kit
 * into a new host (KitSiteHost, SidecarHost, AgentChatHost, FunLabHost).
 *
 * Every symlink in the tree at that commit is left out. Since the 2026-11
 * docs sweep the starter's CLAUDE.md is a git symlink to CONTRIBUTING.md, and
 * on Windows `tar -xf` cannot create a link whose target is not on disk yet
 * ("Cannot create symlink ... No such file or directory"; the link sorts
 * before its target), so every host build failed at "starter extract". A host
 * never uses the starter's repo-level symlinks: they are agent guidance files.
 */
final class StarterArchive
{
    /** @return list<string> */
    public static function command(string $repo, string $commit, string $out, array $environment = []): array
    {
        $git = new SourceGit($repo);
        $tree = new Process($git->command(['ls-tree', '-r', '--full-tree', $commit]), $git->root(), $git->environment() + $environment);
        $tree->run();
        if (! $tree->isSuccessful()) {
            throw new RuntimeException("git ls-tree {$commit} failed in {$repo}: ".trim($tree->getErrorOutput()));
        }

        $excludes = [];
        foreach (preg_split('/\R/', trim($tree->getOutput())) ?: [] as $line) {
            // "<mode> <type> <object>\t<path>"
            if (str_starts_with($line, '120000 ') && str_contains($line, "\t")) {
                $excludes[] = ':(exclude)'.substr($line, strpos($line, "\t") + 1);
            }
        }

        $command = $git->command(['archive', '--format=tar', '-o', $out, $commit]);

        return $excludes === [] ? $command : [...$command, '--', '.', ...$excludes];
    }

    public static function environment(string $repo): array
    {
        return (new SourceGit($repo))->environment();
    }
}
