<?php

declare(strict_types=1);

namespace App\Lab\Judging\Artifacts;

use RuntimeException;

/**
 * What a judge may see of a site, and nothing else (research 7.6): captures
 * named by route and viewport, the rendered and first-byte HTML, interaction
 * captures, the gate results and the inspector's evidence. Every file is hashed
 * so a score records exactly which bytes it judged.
 *
 * The pack is built from a scoring point's artifact directory. The builder's
 * transcript, DONE message and any score are not in that directory and have no
 * field here, which is the structural half of the sanitary-context rule.
 */
final class ArtifactPack
{
    /** @var array<string,string> name => absolute path */
    private array $files = [];

    /** @param array<string,mixed> $measures gates.mjs result @param list<array<string,mixed>> $gates */
    public function __construct(public readonly string $dir, public readonly array $measures, public readonly array $gates)
    {
        foreach ($measures['routes'] ?? [] as $r) {
            foreach ($r['captures'] ?? [] as $width => $rel) {
                $this->add("capture/{$r['route']}/{$width}", $rel);
            }
            foreach (['rest', 'hover', 'focus'] as $kind) {
                if (isset($r['interaction'][$kind])) {
                    $this->add("interaction/{$r['route']}/{$kind}", $r['interaction'][$kind]);
                }
            }
            if (isset($r['rendered']['file'])) {
                $this->add("html/{$r['route']}", $r['rendered']['file']);
            }
            if (isset($r['ssr']['file'])) {
                $this->add("ssr/{$r['route']}", $r['ssr']['file']);
            }
        }
        foreach (['gates.json', 'inspection.json'] as $name) {
            $this->add($name, $name);
        }
    }

    private function add(string $name, string $relative): void
    {
        $path = $this->dir.'/'.ltrim($relative, '/');
        if (is_file($path)) {
            $this->files[$name] = $path;
        }
    }

    /** @return list<string> */
    public function routes(): array
    {
        return array_values(array_map(static fn ($r) => (string) $r['route'], $this->measures['routes'] ?? []));
    }

    public function has(string $name): bool
    {
        return isset($this->files[$name]);
    }

    public function path(string $name): string
    {
        return $this->files[$name] ?? throw new RuntimeException("The artifact pack has no {$name}.");
    }

    public function read(string $name): string
    {
        return (string) file_get_contents($this->path($name));
    }

    /** @return array<string,string> name => sha256, for every file, sorted */
    public function hashes(): array
    {
        $out = [];
        foreach ($this->files as $name => $path) {
            $out[$name] = hash_file('sha256', $path);
        }
        ksort($out);

        return $out;
    }

    /** @param list<string> $names @return array<string,string> */
    public function hashesOf(array $names): array
    {
        $all = $this->hashes();
        $out = [];
        foreach ($names as $n) {
            if (isset($all[$n])) {
                $out[$n] = $all[$n];
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string,mixed> the gates.mjs facts for one route */
    public function route(string $route): array
    {
        foreach ($this->measures['routes'] ?? [] as $r) {
            if ($r['route'] === $route) {
                return $r;
            }
        }

        return [];
    }
}
