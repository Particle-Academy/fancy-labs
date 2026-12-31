<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Tests\TestSpec;

/**
 * Which kit packages the lab tests, and where a lane records that it ran them.
 *
 * ## Why this is a map and not a column on the test
 *
 * A lab test does not name a package. It names a lab (documents, flow, sites),
 * a documents `kind`, and lanes, each with a runtime. The package under test
 * follows from those: a workbook test on a `node` lane writes through
 * `@particle-academy/holy-sheet` (the holy-sheet-js repo), the same test on a
 * `php` lane through `particle-academy/holy-sheet`. So a test is "defined for"
 * a package when it is approved, is in that package's lab (and kind), and has a
 * configured lane on that package's runtime.
 *
 * ## Keyed by REPO name
 *
 * Registry names collide across ecosystems -- `fancy-flow` is both the npm
 * engine's short name and the PyPI distribution of the Python port -- and npm's
 * `@particle-academy/holy-sheet` is published from the `holy-sheet-js` repo. The
 * repo name is the one identifier that is unique, that the pre-push hook can
 * read off `origin`, and that `lab-certificates/<package>/<version>.json` can
 * use as a path segment.
 *
 * ## Role: which part of the lane's stack names the package
 *
 * | role | stack key | lanes that exercise it |
 * |---|---|---|
 * | writer | `writer` | every lane, model or reference control |
 * | engine | `engine` | every flow lane |
 * | tools | `tools` | model lanes only: a reference graph never calls the authoring tools |
 * | builder | `builder` | model lanes only: a reference page never calls the builder agent |
 *
 * Each entry's `reference` in the stack is the commit the lane observed
 * installed. That is what `lab:certify` matches against.
 */
final class CertifiedPackages
{
    /**
     * @var array<string, array{ecosystem:string, name:string, lab:string, kind:?string, runtime:?string, role:string}>
     */
    private const PACKAGES = [
        // Documents: the writer + reader the build's writes go through.
        'holy-sheet' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/holy-sheet', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'workbook', 'runtime' => 'php', 'role' => 'writer'],
        'holy-sheet-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/holy-sheet', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'workbook', 'runtime' => 'node', 'role' => 'writer'],
        'holy-sheet-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-holy-sheet', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'workbook', 'runtime' => 'python', 'role' => 'writer'],
        'dark-slide' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/dark-slide', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'deck', 'runtime' => 'php', 'role' => 'writer'],
        'dark-slide-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/dark-slide', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'deck', 'runtime' => 'node', 'role' => 'writer'],
        'dark-slide-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-dark-slide', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'deck', 'runtime' => 'python', 'role' => 'writer'],
        'last-word' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/last-word', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'document', 'runtime' => 'php', 'role' => 'writer'],
        'last-word-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/last-word', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'document', 'runtime' => 'node', 'role' => 'writer'],
        'last-word-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-last-word', 'lab' => TestSpec::LAB_DOCUMENTS, 'kind' => 'document', 'runtime' => 'python', 'role' => 'writer'],

        // Flow: the engine that executed the graph, and the tools that built it.
        'fancy-flow-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-flow-php', 'lab' => TestSpec::LAB_FLOW, 'kind' => null, 'runtime' => 'php', 'role' => 'engine'],
        'fancy-flow' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow', 'lab' => TestSpec::LAB_FLOW, 'kind' => null, 'runtime' => 'node', 'role' => 'engine'],
        'fancy-flow-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-flow', 'lab' => TestSpec::LAB_FLOW, 'kind' => null, 'runtime' => 'python', 'role' => 'engine'],
        'fancy-flow-rs' => ['ecosystem' => 'crates', 'name' => 'fancy-flow', 'lab' => TestSpec::LAB_FLOW, 'kind' => null, 'runtime' => 'rust', 'role' => 'engine'],
        // The authoring tools are PHP on every lane, whichever engine runs the graph.
        'fancy-flow-mcp' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-flow-mcp', 'lab' => TestSpec::LAB_FLOW, 'kind' => null, 'runtime' => null, 'role' => 'tools'],

        // Sites: the page model the ops apply to, and the agent that builds it.
        // `php` is the lab lane driver; the writer itself is the measured Python host.
        'fancy-hash-chain' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-hash-chain', 'lab' => TestSpec::LAB_SITES, 'kind' => 'hash-chain', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-trading-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-trading', 'lab' => TestSpec::LAB_SITES, 'kind' => 'trading-core', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-flow-mcp-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow-mcp-js', 'lab' => TestSpec::LAB_SITES, 'kind' => 'flow-mcp-node', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-catalog-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-catalog', 'lab' => TestSpec::LAB_SITES, 'kind' => 'catalog-python', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-features-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-features', 'lab' => TestSpec::LAB_SITES, 'kind' => 'features-python', 'runtime' => 'php', 'role' => 'writer'],
        'fine-print-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-fine-print', 'lab' => TestSpec::LAB_SITES, 'kind' => 'pdf-reader-python', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-chat-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-chat-core', 'lab' => TestSpec::LAB_SITES, 'kind' => 'chat-python', 'runtime' => 'php', 'role' => 'writer'],
        'laravel-catalog' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-catalog', 'lab' => TestSpec::LAB_SITES, 'kind' => 'catalog-laravel', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-catalog-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-catalog', 'lab' => TestSpec::LAB_SITES, 'kind' => 'catalog-node', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-tui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-tui', 'lab' => TestSpec::LAB_SITES, 'kind' => 'tui-consumer', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-audio' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-audio', 'lab' => TestSpec::LAB_SITES, 'kind' => 'audio-consumer', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-pwa' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-pwa', 'lab' => TestSpec::LAB_SITES, 'kind' => 'pwa-lifecycle', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-code' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-code', 'lab' => TestSpec::LAB_SITES, 'kind' => 'code-editor', 'runtime' => 'php', 'role' => 'writer'],
        'react-native-fancy' => ['ecosystem' => 'npm', 'name' => '@particle-academy/react-native-fancy', 'lab' => TestSpec::LAB_SITES, 'kind' => 'react-native', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-devtools' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-devtools', 'lab' => TestSpec::LAB_SITES, 'kind' => 'devtools-panel', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-heuristics-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-heuristics-js', 'lab' => TestSpec::LAB_SITES, 'kind' => 'heuristics-collector', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-heuristics-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-heuristics', 'lab' => TestSpec::LAB_SITES, 'kind' => 'heuristics-python', 'runtime' => 'php', 'role' => 'writer'],
        'fancy-cms' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cms', 'lab' => TestSpec::LAB_SITES, 'kind' => 'page', 'runtime' => 'php', 'role' => 'writer'],
        'charlotte' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/charlotte', 'lab' => TestSpec::LAB_SITES, 'kind' => 'page', 'runtime' => 'php', 'role' => 'builder'],
    ];

    /** @return array<string, array{ecosystem:string, name:string, lab:string, kind:?string, runtime:?string, role:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, lab:string, kind:?string, runtime:?string, role:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /** Whether lanes must have a model builder to exercise this package. */
    public static function needsModel(array $entry): bool
    {
        return in_array($entry['role'], ['tools', 'builder'], true);
    }

    /**
     * The commit a settled lane observed for this package, or null when the lane
     * did not run it (another runtime, another package, or a commit nobody
     * recorded).
     *
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $stack
     */
    public static function observedCommit(array $entry, string $runtime, string $builder, array $stack): ?string
    {
        if ($entry['runtime'] !== null && $entry['runtime'] !== $runtime) {
            return null;
        }

        if (self::needsModel($entry) && $builder !== 'model') {
            return null;
        }

        $part = $stack[$entry['role']] ?? null;

        // Documents lanes store the builder KIND (`model`) as a string under
        // `builder`; only a sites lane records a builder package there.
        if (! is_array($part) || ($part['name'] ?? null) !== $entry['name'] || ($part['provenance'] ?? null) === 'identity-only') {
            return null;
        }
        if (($part['provenance'] ?? null) === 'root-probe' && UsedPackages::completedProbeRoot($part) === null) {
            return null;
        }

        $reference = strtolower((string) ($part['reference'] ?? ''));

        return preg_match('/^[0-9a-f]{40}$/', $reference) === 1 ? $reference : null;
    }
}
