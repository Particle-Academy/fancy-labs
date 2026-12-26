<?php

declare(strict_types=1);

namespace App\Flow\Nodes;

use FancyFlow\Contracts\NodeExecutor;
use FancyFlow\Nodes\Support\Expr;
use FancyFlow\Runtime\ExecutionContext;
use FancyFlow\Runtime\Port;

/**
 * `lab_assert` — test an expectation and route on the answer.
 *
 * Two decisions here are the reason this node exists.
 *
 * **It publishes `pass`/`fail` and no `out`.** That is the exact shape which,
 * before `fancy-flow-php` 0.44.0, silently stopped delivering when the engine
 * could not see a host's kinds. Keeping it in the lab means a regression of
 * that class fails a scenario instead of being reasoned about.
 *
 * **It resolves with `Expr::UNRESOLVED` semantics, not truthiness alone.** An
 * expression naming a path that does not exist is a BROKEN ASSERTION, not a
 * failed one — reporting "assertion failed" for a typo'd path is how a lab
 * sends someone to debug data that was never the problem.
 *
 * Both routes retain the original `in` payload as `value`. An expression may
 * check only a count or flag; downstream nodes still need the records it checked.
 */
final class LabAssertExecutor implements NodeExecutor
{
    public function execute(ExecutionContext $ctx): mixed
    {
        $expression = (string) $ctx->option('expression', '');
        $expectation = (string) $ctx->option('expectation', '');

        $resolution = $this->resolve($expression, $ctx->inputs);

        if ($resolution === null) {
            // Unresolvable path. Fail LOUDLY and say why, rather than reporting
            // a tidy `passed: false` that sends a reader to the wrong place.
            return Port::branch('fail', [
                'passed' => false,
                'actual' => null,
                'expectation' => $expectation,
                'value' => $ctx->input('in'),
                'broken' => true,
                'reason' => sprintf(
                    'Expression %s did not resolve against this node\'s inputs. That is a broken assertion, not a failed one — the path names nothing, so there was never a value to test.',
                    $expression,
                ),
            ]);
        }

        $passed = Expr::truthy($resolution->value);

        return Port::branch($passed ? 'pass' : 'fail', [
            'passed' => $passed,
            'actual' => Expr::text($resolution->value),
            'expectation' => $expectation,
            'value' => $ctx->input('in'),
        ]);
    }

    /**
     * Resolve the expression, distinguishing "did not resolve" from "resolved
     * to something falsy". Returns null when the path names nothing.
     */
    private function resolve(string $expression, array $inputs): ?object
    {
        $trimmed = trim($expression);

        // A bare `{{ path }}` is the normal spelling; anything else is treated
        // as a literal path so `in.count` works too.
        if (str_starts_with($trimmed, '{{') && str_ends_with($trimmed, '}}')) {
            $trimmed = trim(substr($trimmed, 2, -2));
        }

        $resolution = Expr::tryResolvePath($trimmed, $inputs);

        return $resolution->resolved ? $resolution : null;
    }
}
