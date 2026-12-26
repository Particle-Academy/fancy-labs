<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\KindId;

/**
 * The node kinds a flow test may require, by their BARE names.
 *
 * Bare, through `KindId::bare()`, because that is the form `ScenarioCoverageTest`
 * and the run check compare against. A canonical `@particle-academy/...` id in a
 * test would be rejected at run time as "the agent did not use the required
 * kind", which reads as an agent failure and is not one.
 */
final class FlowKinds
{
    /** @return list<string> */
    public static function bare(): array
    {
        return array_values(array_map(
            static fn ($kind): string => KindId::bare($kind->name),
            app(NodeKindRegistry::class)->all(),
        ));
    }

    /** @return list<array{name:string, category:string, label:string}> */
    public static function catalogue(): array
    {
        $rows = array_map(static fn ($kind): array => [
            'name' => KindId::bare($kind->name),
            'category' => (string) $kind->category,
            'label' => (string) $kind->label,
        ], app(NodeKindRegistry::class)->all());

        usort($rows, static fn (array $a, array $b): int => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

        return array_values($rows);
    }
}
