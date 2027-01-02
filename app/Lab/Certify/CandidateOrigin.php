<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * Where a lane candidate's commit is fetched from: the public repo on GitHub, or
 * the checkout beside the lab. Local is for a commit that must not be public yet,
 * such as an unreleased security fix. The same SHA is the same tree either way,
 * and the record says which one was read.
 */
final class CandidateOrigin
{
    private function __construct(private readonly string $repo, private readonly string $location, private readonly bool $local) {}

    public static function make(string $repo, string $source = 'github'): self
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/', $repo) !== 1) {
            throw new RuntimeException('A candidate needs a repo name such as holy-sheet-js.');
        }
        if ($source === 'github') {
            return new self($repo, 'https://github.com/Particle-Academy/'.$repo, false);
        }
        if ($source !== 'local') {
            throw new RuntimeException("--source is github or local, not {$source}.");
        }
        $root = (string) (config('lab.certify.local_repos') ?: dirname(base_path()));
        $path = realpath($root.'/'.$repo);
        // A submodule checkout has a .git file, a plain clone has a .git directory.
        if ($path === false || ! file_exists($path.'/.git')) {
            throw new RuntimeException("There is no local checkout of {$repo} beside the lab. Nothing was changed.");
        }

        return new self($repo, str_replace('\\', '/', $path), true);
    }

    public function isLocal(): bool
    {
        return $this->local;
    }

    /** For `git fetch` and Composer's vcs repository. */
    public function gitUrl(): string
    {
        return $this->local ? $this->location : $this->location.'.git';
    }

    /** As pip records it in direct_url.json, without `git+`. */
    public function pipUrl(): string
    {
        return $this->local ? 'file:///'.ltrim($this->location, '/') : $this->location;
    }

    /** The name of the temporary entry in the lab's own composer.json. */
    public function composerRepository(): string
    {
        return 'lab-local-'.$this->repo;
    }

    /** What the candidate record, and so every run, says about it. */
    public function label(): string
    {
        return $this->local ? 'local:'.$this->location : 'github';
    }
}
