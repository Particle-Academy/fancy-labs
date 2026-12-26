<?php

declare(strict_types=1);

namespace App\Lab\Records;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * One directory of run artifacts, read-only: what is in it, classified by
 * CliSurfaces::ARTIFACTS, and a way to open ONE of those files.
 *
 * ## Why traversal is impossible rather than checked
 *
 * `resolve()` never builds a path from what a request asked for. It enumerates
 * the directory, and returns a file only when the requested relative path is
 * EXACTLY one of the enumerated, classified entries. `../`, an absolute path, a
 * drive letter, a backslash or a percent-encoding can only ever fail to match.
 * The realpath check after it is belt and braces against a symlink inside the
 * directory pointing out of it.
 *
 * A file nothing classifies is LISTED (as `unclassified`) but never served: a
 * new artifact type shows up on the page as a visible gap instead of being
 * silently absent, and CliSurfacesTest fails until it is registered.
 */
final class ArtifactDirectory
{
    /** The served app's framework scratch: cache, sessions, compiled views. */
    private const SCRATCH = '#^(serve/)?storage/(framework|app)/#';

    public function __construct(private readonly string $root, private readonly string $where) {}

    public function exists(): bool
    {
        return is_dir($this->root);
    }

    /**
     * @return array{files: list<array{path:string, type:string, label:string, bytes:int}>, unclassified: list<string>, scratch: int}
     */
    public function listing(): array
    {
        $files = [];
        $unclassified = [];
        $scratch = 0;

        if (! $this->exists()) {
            return ['files' => [], 'unclassified' => [], 'scratch' => 0];
        }

        $base = strlen(rtrim(str_replace('\\', '/', $this->root), '/')) + 1;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $file->getPathname()), $base);
            if (preg_match(self::SCRATCH, $relative) === 1 || str_ends_with($relative, '.gitignore')) {
                $scratch++;

                continue;
            }
            $type = CliSurfaces::classify($this->where, $relative);
            if ($type === null) {
                $unclassified[] = $relative;

                continue;
            }
            $files[] = ['path' => $relative] + $type + ['bytes' => (int) $file->getSize()];
        }

        usort($files, static fn (array $a, array $b): int => [$a['type'], $a['path']] <=> [$b['type'], $b['path']]);
        sort($unclassified);

        return ['files' => $files, 'unclassified' => $unclassified, 'scratch' => $scratch];
    }

    /** The absolute path of a listed, classified file, or null. */
    public function resolve(string $relative): ?string
    {
        foreach ($this->listing()['files'] as $file) {
            if ($file['path'] !== $relative) {
                continue;
            }
            $path = realpath($this->root.'/'.$file['path']);
            $root = realpath($this->root);
            if ($path === false || $root === false) {
                return null;
            }
            $path = str_replace('\\', '/', $path);
            $root = rtrim(str_replace('\\', '/', $root), '/').'/';

            return str_starts_with($path, $root) ? $path : null;
        }

        return null;
    }

    /** Decoded JSON of a listed file, or null. @return array<mixed>|null */
    public function json(string $relative): ?array
    {
        $path = $this->resolve($relative);
        $decoded = $path === null ? null : json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /** Response headers for a served artifact: nothing it contains can run. */
    public static function headers(string $relative): array
    {
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $type = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'jpg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            'json' => 'application/json; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
            'log', 'txt' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };

        $headers = [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            // Rendered HTML is shown as captured, with no script, no network and
            // no same-origin access: a page the lab collected is untrusted.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox",
            'Cache-Control' => 'private, no-store',
        ];
        if ($type === 'application/octet-stream') {
            $headers['Content-Disposition'] = 'attachment; filename="'.basename($relative).'"';
        }

        return $headers;
    }
}
