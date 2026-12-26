<?php

declare(strict_types=1);

namespace App\Lab\InertiaServer;

/** The Inertia server packages, and the one test and lane reference that covers each. */
final class InertiaServerPackages
{
    public const REPO = 'fancy-inertia-server';

    public const NODE_REPO = 'fancy-inertia-server-js';

    private const PACKAGES = [
        self::REPO => ['ecosystem' => 'pypi', 'name' => 'fancy-inertia-server'],
        self::NODE_REPO => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-inertia-server'],
    ];

    private const TESTS = [
        self::REPO => ['slug' => 'fancy-inertia-server-v1', 'reference' => 'inertia-server-v1', 'candidate' => 'isolated-python'],
        self::NODE_REPO => ['slug' => 'fancy-inertia-server-js-v1', 'reference' => 'inertia-server-js-v1', 'candidate' => 'isolated-npm'],
    ];

    /** @return array{ecosystem:string, name:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /** @return list<string> */
    public static function repos(): array
    {
        return array_keys(self::PACKAGES);
    }

    /** How the candidate is retained: the `kind` its installer records. */
    public static function candidateKind(string $repo): string
    {
        return self::TESTS[$repo]['candidate'];
    }

    public static function forSlug(string $slug): ?string
    {
        foreach (self::TESTS as $repo => $test) {
            if ($test['slug'] === $slug) {
                return $repo;
            }
        }

        return null;
    }

    /** The references a test may run: never the other package's. @return list<string> */
    public static function referencesFor(string $slug): array
    {
        $repo = self::forSlug($slug);

        return $repo === null ? [] : [self::TESTS[$repo]['reference']];
    }
}
