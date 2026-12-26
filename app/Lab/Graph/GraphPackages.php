<?php

declare(strict_types=1);

namespace App\Lab\Graph;

/**
 * The packages the `graph` benchmark loads, and where each goes.
 *
 * `fancy-graph` is packed from its commit and installed into the benchmark's
 * own fixture project (App\Lab\Graph\GraphFixture), never into the lab's
 * node_modules. Its 3D view needs `@particle-academy/fancy-3d-three`, which the
 * fixture installs at the version the candidate is built and tested against;
 * npm installs the peers (three, fancy-3d, React) as a consumer gets them.
 * Selected core/adapter tarballs replace only those packages in a private
 * derivation; the original resolved fixture stays untouched for restore.
 */
final class GraphPackages
{
    public const REPO = 'fancy-graph';

    private const PACKAGES = [
        'fancy-graph' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-graph', 'target' => 'fixture', 'runtime' => 'node'],
        'fancy-3d' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-3d', 'target' => 'fixture', 'runtime' => 'node'],
        'fancy-3d-three' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-3d-three', 'target' => 'fixture', 'runtime' => 'node'],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string, runtime:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string, runtime:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /**
     * Where the benchmark keeps its fixture, and how long a driven session may run.
     * Defaults live here so the kind needs no edit to config/lab.php; an
     * `lab.graph` entry there, if one is ever added, wins.
     *
     * @return array{root:string, timeout:int}
     */
    public static function config(): array
    {
        $c = (array) config('lab.graph', []);

        return [
            'root' => (string) ($c['root'] ?? env('FLABS_GRAPH_ROOT', storage_path('app/graph'))),
            'timeout' => (int) ($c['timeout'] ?? env('FLABS_GRAPH_TIMEOUT', 600)),
        ];
    }
}
