<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use RuntimeException;

/** Explicit metadata for read-only source provenance, including linked worktrees. */
final class SourceGit
{
    private readonly string $root;

    public function __construct(string $root, private readonly string $binary = 'git')
    {
        $real = realpath($root);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('The source Git root does not exist.');
        }
        $this->root = str_replace('\\', '/', $real);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function environment(): array
    {
        return CertificateGit::environmentFor($this->root) + ['GIT_OPTIONAL_LOCKS' => '0'];
    }

    public function command(array $arguments): array
    {
        if (! in_array($arguments[0] ?? null, ['rev-parse', 'ls-tree', 'show', 'archive', 'status', 'log', 'diff', 'describe', 'ls-files', 'rev-list'], true)) {
            throw new RuntimeException('The source Git interface is read-only.');
        }
        $metadata = $this->metadata();

        return [$this->binary, '--git-dir='.$metadata, '--work-tree='.$this->root, ...$arguments];
    }

    private function metadata(): string
    {
        $path = $this->root.'/.git';
        // Starter candidates are deliberately retained as private bare repos.
        if (! file_exists($path) && is_file($this->root.'/HEAD') && is_file($this->root.'/config')) {
            $path = $this->root;
        }
        if (is_file($path)) {
            $text = trim((string) file_get_contents($path));
            if (! str_starts_with($text, 'gitdir: ')) {
                throw new RuntimeException('Invalid source Git metadata link.');
            }
            $path = substr($text, 8);
            if (! str_starts_with($path, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/D', $path) !== 1) {
                $path = $this->root.'/'.$path;
            }
        }
        $metadata = realpath($path);
        if ($metadata === false || ! is_dir($metadata) || ! is_file($metadata.'/HEAD')) {
            throw new RuntimeException('Source Git metadata is missing; refusing repository discovery.');
        }
        $common = $metadata;
        if (is_file($metadata.'/commondir')) {
            $commonPath = trim((string) file_get_contents($metadata.'/commondir'));
            $common = realpath(str_starts_with($commonPath, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/D', $commonPath) === 1
                ? $commonPath : $metadata.'/'.$commonPath);
        }
        if ($common === false || ! is_file($common.'/config')) {
            throw new RuntimeException('Source Git common metadata is missing.');
        }

        return str_replace('\\', '/', $metadata);
    }
}
