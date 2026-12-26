<?php

declare(strict_types=1);

namespace App\Flow;

use FancyFlow\Capabilities\LlmClient;
use FancyFlow\Capabilities\LlmRouteChoice;
use FancyFlow\Capabilities\LlmRouteRequest;
use RuntimeException;

/**
 * The lab's `llm_router` model: it takes the FIRST declared route, every time.
 *
 * ## Why not a live model
 *
 * The router used to be answered by Prism against a real model, so the flow lab
 * made a network call from inside a box its own docblock calls hermetic. Run on
 * 2026-09-14, the smart-routing reference sent "I was charged twice for the
 * same invoice" down the TECHNICAL route: the verdict on the graph depended on
 * one model's reading of one prompt that run.
 *
 * Lanes make that untenable rather than merely untidy. A Flow lane compares
 * ENGINES on the same graph, and the Node, Python and Rust lanes answer the
 * router with this same rule. A live answer per engine would make two lanes
 * differ because a model sampled differently, and the run room would show it as
 * an engine divergence.
 *
 * The first route is chosen because it is a rule every port can state in one
 * line and nobody can mistake for judgement. What is under test is whether the
 * graph ROUTES — declares its routes, wires each port, rejoins — not whether a
 * model classifies a message well.
 */
final class LabRouteClient implements LlmClient
{
    public const REASON = 'The lab routes deterministically: the first declared route.';

    public function chooseRoute(LlmRouteRequest $request): LlmRouteChoice
    {
        $ports = $request->ports();

        if ($ports === []) {
            throw new RuntimeException('llm_router has no routes to choose from.');
        }

        return new LlmRouteChoice($ports[0], self::REASON);
    }
}
