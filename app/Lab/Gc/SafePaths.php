<?php

declare(strict_types=1);

namespace App\Lab\Gc;

/**
 * Deleting inside ONE root, and nowhere else (App\Lab\Gc\LabGc).
 *
 * A path is deletable only when it exists, resolves strictly inside the root
 * (never the root itself), and is not itself a link: a target that is a
 * symlink or a junction, or that climbs out with `..`, is refused.
 *
 * Inside a directory being removed, a link is never followed: the link itself
 * is removed and whatever it points at is left alone. Windows junctions are not
 * reliably reported by is_link(), so a child is also treated as a link when its
 * real path is not its parent's real path plus its own name.
 */
final class SafePaths
{
    private readonly ?string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        $this->root = $real === false ? null : self::norm($real);
    }

    public function root(): ?string
    {
        return $this->root;
    }

    /** The real path when $path may be deleted under the root, else null. */
    public function contained(string $path): ?string
    {
        return $this->check($path)['real'];
    }

    /**
     * Why $path may not be deleted, or null when it may.
     *
     * @return array{real: ?string, why: ?string}
     */
    public function check(string $path): array
    {
        if ($this->root === null) {
            return ['real' => null, 'why' => 'the lab storage root does not exist'];
        }
        if (! file_exists($path) && ! is_link($path)) {
            return ['real' => null, 'why' => 'it no longer exists'];
        }
        $real = realpath($path);
        if ($real === false) {
            return ['real' => null, 'why' => 'its real path cannot be resolved (a dangling link?)'];
        }
        $real = self::norm($real);
        if (! self::inside($real, $this->root)) {
            return ['real' => null, 'why' => 'it resolves outside the lab storage ('.$real.'), so it is refused'];
        }
        if (self::isLink($path)) {
            return ['real' => null, 'why' => 'it is a link, so it is refused'];
        }

        return ['real' => $real, 'why' => null];
    }

    /**
     * Delete $path (a file or a directory) without following any link in it.
     *
     * @return array{ok: bool, files: int, bytes: int, error: ?string}
     */
    public function delete(string $path): array
    {
        $check = $this->check($path);
        if ($check['real'] === null) {
            return ['ok' => false, 'files' => 0, 'bytes' => 0, 'error' => 'Refused '.$path.': '.$check['why']];
        }
        $files = 0;
        $bytes = 0;
        $errors = [];
        $real = $check['real'];
        if (is_dir($real)) {
            self::removeTree($real, $files, $bytes, $errors);
        } else {
            $size = (int) @filesize($real);
            if (self::unlink($real)) {
                $files++;
                $bytes += $size;
            } else {
                $errors[] = 'could not remove '.$real;
            }
        }
        clearstatcache();
        $gone = ! file_exists($real);

        return ['ok' => $gone && $errors === [], 'files' => $files, 'bytes' => $bytes,
            'error' => $gone && $errors === [] ? null : implode('; ', array_slice($errors === [] ? ['still there after the delete: '.$real] : $errors, 0, 5))];
    }

    /**
     * Files and bytes under $path, not following links.
     *
     * @return array{0: int, 1: int}
     */
    public static function measure(string $path): array
    {
        if (self::isLink($path)) {
            return [0, 0];
        }
        if (is_file($path)) {
            return [1, (int) @filesize($path)];
        }
        $files = 0;
        $bytes = 0;
        self::walk($path, static function (string $file) use (&$files, &$bytes): void {
            $files++;
            $bytes += (int) @filesize($file);
        });

        return [$files, $bytes];
    }

    /**
     * Visit every regular file under $dir, not following links.
     *
     * @param  callable(string): void  $visit
     */
    public static function walk(string $dir, callable $visit): void
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $dir.'/'.$name;
            if (is_link($child)) {
                continue;
            }
            if (is_dir($child)) {
                // Only a directory can be a junction, and resolving a path is the
                // slow part: over a million files, so ask it of directories alone.
                if (! self::isLink($child, $dir)) {
                    self::walk($child, $visit);
                }
            } elseif (is_file($child)) {
                $visit($child);
            }
        }
    }

    /** Is $path a symlink or a junction (its real path is not its parent's real path plus its name)? */
    public static function isLink(string $path, ?string $parent = null): bool
    {
        if (is_link($path)) {
            return true;
        }
        $real = realpath($path);
        $dir = realpath($parent ?? dirname($path));
        if ($real === false || $dir === false) {
            return file_exists($path) || is_link($path);
        }

        return strtolower(self::norm($real)) !== strtolower(rtrim(self::norm($dir), '/').'/'.basename(str_replace('\\', '/', $path)));
    }

    public static function norm(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    public static function inside(string $path, string $root): bool
    {
        return str_starts_with(strtolower(self::norm($path)).'/', strtolower(self::norm($root)).'/')
            && strtolower(self::norm($path)) !== strtolower(self::norm($root));
    }

    /** @param list<string> $errors */
    private static function removeTree(string $dir, int &$files, int &$bytes, array &$errors): void
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            $errors[] = 'could not read '.$dir;

            return;
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $dir.'/'.$name;
            if (self::isLink($child, $dir)) {
                // The link goes; what it points at stays.
                if (! (@rmdir($child) || @unlink($child))) {
                    $errors[] = 'could not remove the link '.$child;
                }

                continue;
            }
            if (is_dir($child)) {
                self::removeTree($child, $files, $bytes, $errors);

                continue;
            }
            $size = (int) @filesize($child);
            if (self::unlink($child)) {
                $files++;
                $bytes += $size;
            } else {
                $errors[] = 'could not remove '.$child;
            }
        }
        if (! @rmdir($dir)) {
            @chmod($dir, 0o777);
            if (! @rmdir($dir)) {
                $errors[] = 'could not remove the directory '.$dir;
            }
        }
    }

    /** Unlink, clearing a read-only bit first if Windows refuses (git objects are read-only). */
    private static function unlink(string $file): bool
    {
        if (@unlink($file)) {
            return true;
        }
        @chmod($file, 0o666);

        return @unlink($file);
    }
}
