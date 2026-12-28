<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Tool;
use ReflectionProperty;

final class FlowToolIdentity
{
    /**
     * @param  list<Tool>  $tools
     * @return list<int>
     */
    public static function ids(array $tools): array
    {
        // The SDK's authorization decorators keep the original Tool as inner.
        // Follow only that SDK boundary; never replace identity with a name or
        // schema comparison. Integers also bound PHPUnit's failure output.
        return array_map(static function (Tool $tool): int {
            $seen = [];
            while ($tool instanceof DelegatingTool) {
                $id = spl_object_id($tool);
                if (isset($seen[$id])) {
                    throw new LogicException('A harness tool decorator contains a cycle.');
                }
                $seen[$id] = true;
                $inner = (new ReflectionProperty(DelegatingTool::class, 'inner'))->getValue($tool);
                if (! $inner instanceof Tool) {
                    throw new LogicException('A harness tool decorator has no original tool.');
                }
                $tool = $inner;
            }

            return spl_object_id($tool);
        }, array_values($tools));
    }
}
