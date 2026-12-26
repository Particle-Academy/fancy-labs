<?php

declare(strict_types=1);

namespace App\Lab;

use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\KindId;

/**
 * Which node kinds the agent has actually built with, and which it has not.
 *
 * This IS the lab's green criterion, so it is written to be hard to fool.
 *
 * ## Three rules, each of which a lazier version gets wrong
 *
 * **1. Only a PASSING run counts.** A kind that appeared in a graph the agent
 * got wrong has not been demonstrated; it has been attempted. Counting attempts
 * produces a number that rises while the thing it measures does not.
 *
 * **2. The universe comes from the live registry, never a list here.** A
 * hand-kept list of kinds is a second copy of the registry, and the failure mode
 * is silent in the worst direction: a kind added upstream is simply absent from
 * the denominator, so coverage reads 100% while the new kind has never been
 * touched. `PackageRegistry` in the showcase drifted exactly this way — ten
 * shipped components missing from a hand-maintained mirror, invisible until
 * something compared the two.
 *
 * **3. Uncoverable kinds are NAMED, not quietly dropped.** `note` is an
 * annotation the engine never executes, and `subgraph` is structural. Excluding
 * them is defensible; excluding them silently is not, because then "everything
 * is covered" and "everything except the two I decided not to count" look
 * identical from the outside. They are listed, with the reason, and reported.
 */
final class Coverage
{
    /**
     * Kinds that cannot be covered by building-and-running, with the reason.
     *
     * Kept explicit and printed in every report. A reader must be able to see
     * the denominator's edges.
     */
    public const UNCOVERABLE = [
        'note' => 'An annotation. The engine never executes it — a run in which a `note` "worked" would mean the engine had started executing comments.',
        'subgraph' => 'Structural. It is a container the runner expands, not a node an author drops onto a canvas and configures.',
    ];

    /** @var array<string, list<string>> kind => tests where BOTH verdicts passed */
    private array $covered = [];

    /** @var array<string, list<string>> kind => tests where the GRAPH held together */
    private array $built = [];

    /**
     * Record a test's kinds.
     *
     * TWO LEVELS, kept apart for the same reason the two verdicts are.
     *
     * **`built`** — the kind appeared in a graph that parses, wires correctly
     * and runs. That is the answer to "can the agent BUILD with every node?",
     * which is the question the lab was asked.
     *
     * **`covered`** — the same, and the workflow also did what was asked. A
     * stronger claim, and the headline.
     *
     * Reporting only the weaker one would overstate; reporting only the
     * stronger one would hide a real result behind a semantic reviewer's
     * strictness, and the reviewer is a model whose verdict moves between runs.
     * Both numbers, labelled, is the only honest version.
     *
     * @param  list<string>  $kinds
     */
    public function record(string $testKey, array $kinds, bool $semanticPassed): void
    {
        foreach ($kinds as $kind) {
            $bare = KindId::bare($kind);

            $this->built[$bare] ??= [];
            if (! in_array($testKey, $this->built[$bare], true)) {
                $this->built[$bare][] = $testKey;
            }

            if (! $semanticPassed) {
                continue;
            }

            $this->covered[$bare] ??= [];
            if (! in_array($testKey, $this->covered[$bare], true)) {
                $this->covered[$bare][] = $testKey;
            }
        }
    }

    /** @return list<string> Kinds the agent has BUILT with successfully. */
    public function builtKinds(): array
    {
        $kinds = array_values(array_intersect(array_keys($this->built), $this->universe()));
        sort($kinds);

        return $kinds;
    }

    /** @return list<string> */
    public function notBuilt(): array
    {
        return array_values(array_diff($this->universe(), array_keys($this->built)));
    }

    /**
     * The question the lab was actually asked: can the agent build complex
     * flows using every node kind?
     */
    public function isBuildGreen(): bool
    {
        return $this->notBuilt() === [];
    }

    /**
     * Every kind the lab is responsible for covering.
     *
     * From the live registry — builtins AND the host's own — so a kind added on
     * either side lands in the denominator on its own.
     *
     * @return list<string>
     */
    public function universe(): array
    {
        $names = array_map(
            static fn ($kind): string => KindId::bare($kind->name),
            app(NodeKindRegistry::class)->all(),
        );

        $names = array_values(array_diff(array_unique($names), array_keys(self::UNCOVERABLE)));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    public function missing(): array
    {
        return array_values(array_diff($this->universe(), array_keys($this->covered)));
    }

    /** @return list<string> */
    public function coveredKinds(): array
    {
        $kinds = array_values(array_intersect(array_keys($this->covered), $this->universe()));
        sort($kinds);

        return $kinds;
    }

    /**
     * GREEN: every coverable kind has been used in at least one passing run.
     *
     * Deliberately not a percentage. A lab reporting "94% covered" invites
     * shipping at 94%, and the two kinds nobody exercised are exactly the ones
     * that will be broken — coverage is not evenly distributed over risk, it is
     * concentrated in whatever was awkward to test.
     */
    public function isGreen(): bool
    {
        return $this->missing() === [];
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $universe = $this->universe();

        return [
            'green' => $this->isGreen(),
            'buildGreen' => $this->isBuildGreen(),
            'covered' => count($this->coveredKinds()),
            'built' => count($this->builtKinds()),
            'total' => count($universe),
            'missing' => $this->missing(),
            'notBuilt' => $this->notBuilt(),
            'uncoverable' => self::UNCOVERABLE,
            'by_kind' => $this->covered,
        ];
    }
}
