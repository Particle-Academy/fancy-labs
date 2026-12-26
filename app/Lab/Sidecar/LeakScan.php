<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Search everything a run captured for the secrets and tokens it used.
 *
 * The needles are every token the host sent or minted (whole, and its payload
 * and signature parts, since a log could print a fragment) and every key, raw
 * and in hex, base64 and base64url. A hit names the file and the needle's
 * LABEL, never its value: the report is itself an artifact.
 *
 * It refuses to run with no needles, and reports how many files and bytes it
 * read, because a scan that searched for nothing, or in nothing, would pass.
 */
final class LeakScan
{
    /** Shorter fragments would match by chance in a large file. */
    private const MIN = 16;

    /**
     * @param  list<string>  $tokens
     * @param  list<string>  $secrets  raw key bytes
     * @return list<array{label:string, value:string}>
     */
    public static function needles(array $tokens, array $secrets): array
    {
        $out = [];
        foreach (array_values(array_unique($tokens)) as $i => $token) {
            $out[] = ['label' => "token {$i}", 'value' => $token];
            foreach (array_slice(explode('.', $token), 1) as $j => $part) {
                $out[] = ['label' => "token {$i} ".($j === 0 ? 'payload' : 'signature'), 'value' => $part];
            }
        }
        foreach (array_values($secrets) as $i => $secret) {
            $base64 = base64_encode($secret);
            foreach (['raw' => $secret, 'hex' => bin2hex($secret), 'HEX' => strtoupper(bin2hex($secret)), 'base64' => $base64,
                'base64url' => rtrim(strtr($base64, '+/', '-_'), '=')] as $form => $value) {
                $out[] = ['label' => "key {$i} {$form}", 'value' => $value];
            }
        }

        return array_values(array_filter($out, static fn (array $n): bool => strlen($n['value']) >= self::MIN));
    }

    /**
     * @param  list<array{label:string, value:string}>  $needles
     * @param  array<string,string>  $texts  more captured text (name => content) that is not a file
     * @return array{files:int, bytes:int, needles:int, hits: list<array{file:string, needle:string}>}
     */
    public static function scan(string $dir, array $needles, array $texts = []): array
    {
        if ($needles === []) {
            throw new RuntimeException('The leak scan was given nothing to search for, so it could not fail.');
        }

        $sources = $texts;
        if (is_dir($dir)) {
            $base = strlen(rtrim(str_replace('\\', '/', $dir), '/')) + 1;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $sources[substr(str_replace('\\', '/', $file->getPathname()), $base)] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        $hits = [];
        $bytes = 0;
        foreach ($sources as $name => $content) {
            $bytes += strlen($content);
            foreach ($needles as $needle) {
                if (str_contains($content, $needle['value'])) {
                    $hits[] = ['file' => (string) $name, 'needle' => $needle['label']];
                }
            }
        }

        return ['files' => count($sources), 'bytes' => $bytes, 'needles' => count($needles), 'hits' => $hits];
    }
}
