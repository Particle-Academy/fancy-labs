<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/**
 * Pin Git's metadata AND working tree. CWD alone permits ancestor discovery
 * when a nested clone's .git disappears between validation and execution.
 */
final class CertificateGit
{
    private readonly string $root;

    public function __construct(string $root, private readonly bool $bare = false, private readonly string $binary = 'git')
    {
        $root = self::normalise($root);
        if (! self::absolute($root) || in_array(basename($root), ['', '.', '..'], true)) {
            throw new RuntimeException('The certificate clone needs an absolute private path.');
        }
        $parent = realpath(dirname($root));
        if ($parent === false || ! is_dir($parent)) {
            throw new RuntimeException('The certificate clone parent does not exist.');
        }
        $this->root = rtrim(self::normalise($parent), '/').'/'.basename($root);
        if (@lstat($this->root) !== false && (! is_dir($this->root) || ! self::same((string) realpath($this->root), $this->root))) {
            throw new RuntimeException('The certificate clone resolves outside its private root.');
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    /** @return array<string,string|false> */
    public function environment(): array
    {
        return self::environmentFor($this->root);
    }

    /** Shared context isolation; callers supply an already canonical root. */
    public static function environmentFor(string $root): array
    {
        return [
            'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_COMMON_DIR' => false,
            'GIT_INDEX_FILE' => false, 'GIT_OBJECT_DIRECTORY' => false,
            'GIT_ALTERNATE_OBJECT_DIRECTORIES' => false, 'GIT_NAMESPACE' => false,
            'GIT_SHALLOW_FILE' => false, 'GIT_PREFIX' => false,
            'GIT_CONFIG_COUNT' => false, 'GIT_CONFIG_PARAMETERS' => false,
            'GIT_CONFIG' => false, 'GIT_QUARANTINE_PATH' => false,
            'GIT_CEILING_DIRECTORIES' => self::normalise(dirname($root)),
            'GIT_DISCOVERY_ACROSS_FILESYSTEM' => '0',
            'GIT_ATTR_NOSYSTEM' => '1',
        ];
    }

    public function command(array $arguments): array
    {
        $index = 0;
        while (($arguments[$index] ?? null) === '-c') {
            if (! is_string($arguments[$index + 1] ?? null)
                || preg_match('/^user\.(?:name|email)=/', $arguments[$index + 1]) !== 1) {
                throw new RuntimeException('Caller configuration cannot replace the private Git target.');
            }
            $index += 2;
        }
        if (! in_array($arguments[$index] ?? null, ['add', 'cat-file', 'checkout', 'commit', 'config', 'diff', 'fetch', 'ls-tree', 'push', 'remote', 'reset', 'rev-parse', 'show', 'status', 'archive', 'rev-list', 'update-ref'], true)) {
            throw new RuntimeException('Caller options cannot override the private Git target.');
        }
        if ($arguments[$index] === 'config' && ! in_array(array_slice($arguments, $index), [
            ['config', '--local', '--bool', 'core.bare', 'true'],
            ['config', '--local', '--unset', 'core.worktree'],
        ], true)) {
            throw new RuntimeException('Caller configuration cannot replace the private Git target.');
        }
        $this->assertMetadata();

        return [...$this->prefix(), ...$arguments];
    }

    /**
     * Check out a commit with each symlink written as a plain file holding its
     * target, which is what git stores for it. For source trees Composer copies
     * into a host: it recreates links with PHP's symlink(), which Windows
     * refuses without elevation. Not for npm candidates: npm leaves a symlink
     * out of the package and would pack the plain file.
     */
    public function checkoutWithLinksAsFiles(string $commit): array
    {
        if (strlen($commit) !== 40 || ! ctype_xdigit($commit)) {
            throw new RuntimeException('A candidate checkout needs a full commit sha.');
        }
        $this->assertMetadata();

        return [...$this->prefix(), '-c', 'core.symlinks=false', 'checkout', '--quiet', '--detach', $commit];
    }

    /** Initial creation also has explicit destination metadata, never discovery. */
    public function initialiseCommand(): array
    {
        if (is_dir($this->root) && array_diff((array) scandir($this->root), ['.', '..']) !== []) {
            throw new RuntimeException('The new certificate clone destination must be empty.');
        }

        // Git clone changes layout when global GIT_DIR is explicit. Init +
        // remote/fetch preserves the same clone while pinning every operation.
        return [...$this->prefix(), 'init', '-q', '-b', 'main'];
    }

    /** A clone without checkout, with the same branches/tags and no discovery. */
    public function cloneFrom(string $remote, callable $run): void
    {
        $this->initialise($run);
        $run($this->command(['remote', 'add', '--', 'origin', $remote]), $this->root, $this->environment());
        $refspec = $this->bare ? '+refs/heads/*:refs/heads/*' : '+refs/heads/*:refs/remotes/origin/*';
        $run($this->command(['fetch', '--quiet', '--tags', 'origin', $refspec]), $this->root, $this->environment());
    }

    public function initialise(callable $run): void
    {
        if (! is_dir($this->root) && ! @mkdir($this->root, 0777, true) && ! is_dir($this->root)) {
            throw new RuntimeException('Could not create the private Git destination.');
        }
        $run($this->initialiseCommand(), $this->root, $this->environment());
        if ($this->bare) {
            // init --bare discards the explicit Git-dir context on supported
            // Git versions when --work-tree is present. Initialise the same
            // object directory, then convert only these two private settings.
            $run($this->command(['config', '--local', '--unset', 'core.worktree']), $this->root, $this->environment());
            $run($this->command(['config', '--local', '--bool', 'core.bare', 'true']), $this->root, $this->environment());
        }
    }

    private function prefix(): array
    {
        return [$this->binary, '--git-dir='.$this->metadataPath(), '--work-tree='.$this->root,
            '-c', 'maintenance.auto=false', '-c', 'gc.auto=0',
            '-c', 'core.autocrlf=false', '-c', 'core.eol=lf', '-c', 'core.attributesFile='];
    }

    private function metadataPath(): string
    {
        return $this->root.($this->bare ? '' : '/.git');
    }

    private function assertMetadata(): void
    {
        $root = realpath($this->root);
        $metadata = realpath($this->metadataPath());
        if ($root === false || ! self::same($root, $this->root) || $metadata === false
            || ! is_dir($metadata) || ! self::same($metadata, $this->metadataPath())
            || ! is_file($metadata.'/HEAD') || ! is_file($metadata.'/config')
            || file_exists($metadata.'/commondir')) {
            throw new RuntimeException('Private certificate Git metadata is missing or escapes the clone; refusing Git.');
        }
    }

    private static function normalise(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    private static function absolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//D', $path) === 1;
    }

    private static function same(string $left, string $right): bool
    {
        $left = self::normalise($left);
        $right = self::normalise($right);

        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($left, $right) === 0 : $left === $right;
    }
}
