<?php

declare(strict_types=1);

namespace App\Lab\Template;

/**
 * The packages the `template` benchmark loads, and where each goes.
 *
 * - `fancy-template` is the candidate: kept as a tree at its commit and
 *   required from a path repository into the benchmark's own Composer host
 *   (App\Lab\Template\TemplateHost), never into the lab itself.
 *
 * - `fancy-template-ui` (template-builder-v1) is packed from its commit and
 *   installed into the builder benchmark's own browser fixture
 *   (App\Lab\Template\BuilderFixture), never into the lab's node_modules.
 * - `fancy-expr` is an optional transitive candidate, retained as a Composer
 *   tree plus a script-free npm companion from the same commit. Consumers
 *   check their installed bytes and measured use before granting credit.
 *
 * fine-print writes the rendered quote. An installed host-path candidate is
 * authoritative; without one, TemplateHost::FINE_PRINT is the release fallback.
 * It remains optional, so certifying fancy-template does not require installing
 * a writer candidate. Only loaded code is credited to either package.
 *
 * The saved-screen reference separately builds the Node leg from this same
 * retained candidate tree and checks it beside PHP in a real kit browser.
 * Python parity remains held by fancy-template's cross-leg suite.
 */
final class TemplatePackages
{
    private const PACKAGES = [
        'fancy-template' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'target' => 'host', 'runtime' => 'php'],
        'fancy-template-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-template-ui', 'target' => 'fixture', 'runtime' => 'node'],
        'fancy-expr' => ['ecosystem' => 'packagist', 'name' => ExpressionCandidate::COMPOSER, 'target' => 'optional', 'runtime' => 'php', 'companion_npm' => ExpressionCandidate::NPM],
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

    /** @return list<string> */
    public static function hostRepos(): array
    {
        return array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === 'host'));
    }
}
