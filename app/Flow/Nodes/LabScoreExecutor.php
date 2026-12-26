<?php

declare(strict_types=1);

namespace App\Flow\Nodes;

use App\Flow\LabNodes;
use FancyFlow\Contracts\NodeExecutor;
use FancyFlow\Runtime\ExecutionContext;

/**
 * `lab_score` — score the incoming value against a configured rubric.
 *
 * The point of this node is its SHAPE, not its arithmetic: the fields it emits
 * are one per criterion, so they cannot be written down statically. Its kind
 * declares a Closure `outputShape`, which serialises to `"dynamic"` in a JSON
 * manifest — and `"dynamic"` tells an authoring agent nothing about whether
 * `{{ in.scores.accuracy }}` will resolve.
 *
 * That is why `describe_node_kind` resolves the closure against the node's real
 * config instead of handing over the marker, and why the lab keeps a node whose
 * shape genuinely moves. A rubric of `["accuracy"]` and one of
 * `["accuracy","tone"]` are different contracts, and an agent that cached the
 * first answer is wrong about the second.
 *
 * The scoring itself is deterministic on purpose. A lab measuring an agent's
 * flow-building cannot also be measuring a model's mood.
 */
final class LabScoreExecutor implements NodeExecutor
{
    public function execute(ExecutionContext $ctx): mixed
    {
        $criteria = LabNodes::criteriaOf($ctx->config());
        $subject = $ctx->input('in');

        $scores = [];
        $total = 0;

        foreach ($criteria as $name) {
            // Deterministic and content-derived: the same input scores the same
            // every run, which is what makes a pre-set expectation checkable.
            $score = $this->scoreFor($name, $subject);
            $scores[$name] = $score;
            $total += $score;
        }

        return [
            'total' => $total,
            'criteria' => $criteria,
            'scores' => $scores,
        ];
    }

    private function scoreFor(string $criterion, mixed $subject): int
    {
        // KEYS SORTED. The same subject must score the same on every engine,
        // and engines do not agree on the order a map's keys come out in:
        // fancy-flow-rs emits `for_each`'s `{count, items}` where PHP emits
        // `{items, count}`. Hashing the encoding as it came scored one input
        // differently per lane, for a reason that was the lab's, not the
        // engine's — JSON key order means nothing.
        $material = json_encode(self::sorted($subject), JSON_UNESCAPED_SLASHES) ?: '';

        // A stable 0-10 derived from the criterion and the subject together, so
        // two criteria over one subject differ and one criterion over two
        // subjects differs. No randomness anywhere.
        return (int) (hexdec(substr(md5($criterion.'|'.$material), 0, 4)) % 11);
    }

    /** Every map's keys in byte order, all the way down; lists keep their order. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }
}
