<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Sites\ReferencePages;
use App\Lab\Tests\TestSpec;

/**
 * Specimen lanes: a sites reference page with a defect PLANTED in it
 * (ReferencePages::specimens), there to prove a check catches that defect.
 *
 * ## How a specimen is scored (every package)
 *
 * A specimen lane PASSES when exactly its planted defect is caught and nothing
 * else is (owner, through the coordinator, 2026-11-13):
 *
 * - it must have FINISHED (clean, failed or unjudged; never cancelled);
 * - a structural plant (`trips` not empty): the structural verdict is `fail`
 *   and the error codes that fired are exactly `trips`. Any other code fails it
 *   (the page broke somewhere else); a missing one fails it (the check missed
 *   the plant). Its semantic verdict does not matter: the page is broken on
 *   purpose;
 * - a semantic-only plant (`trips` empty: a missing fact; the invented fact is
 *   structural since run 573, caught by `unsupported_claim`): the
 *   structural verdict is `pass`. Under the structural policy that is all;
 *   under the full policy the reviewer must also have failed it with the
 *   planted gate among its gates hit.
 *
 * A positive reference (premium, plain) is not a specimen and is judged as any
 * other lane. The plant is recognised in every reference version: `low-contrast`,
 * `low-contrast-v2`, `low-contrast-v3`, all with the same recorded `trips`.
 */
final class Specimens
{
    /** @var array<string, array{trips:list<string>, gate:?string}>|null */
    private static ?array $planted = null;

    /** @return array{name:string, trips:list<string>, gate:?string}|null */
    public static function planted(string $lab, string $builder, ?string $reference): ?array
    {
        if ($lab !== TestSpec::LAB_SITES || $builder !== 'reference' || $reference === null) {
            return null;
        }

        // Every version builds its specimens through ReferencePages::specimens,
        // with images (the superset: missing-alt exists only with images).
        self::$planted ??= array_map(
            static fn (array $s): array => ['trips' => $s['trips'], 'gate' => $s['gate']],
            ReferencePages::specimens(true),
        );

        $name = preg_replace('/-v\d+$/', '', $reference);
        $plant = self::$planted[$name] ?? null;

        return $plant === null ? null : ['name' => $name, ...$plant];
    }

    /**
     * Why a specimen lane does not pass, or null when it does.
     *
     * @param  array{status:string, structural?:?string, semantic?:?string, errors?:list<string>, gates_hit?:list<string>, specimen:array{name:string, trips:list<string>, gate:?string}}  $lane
     */
    public static function refusal(string $judged, array $lane): ?string
    {
        $plant = $lane['specimen'];
        if (! in_array($lane['status'], JudgingPolicy::FINISHED, true)) {
            return "did not finish ({$lane['status']})";
        }

        $fired = array_values(array_unique($lane['errors'] ?? []));
        sort($fired);
        $trips = $plant['trips'];
        sort($trips);
        $structural = $lane['structural'] ?? null;

        if ($trips !== []) {
            $missed = array_values(array_diff($trips, $fired));
            $extra = array_values(array_diff($fired, $trips));
            if ($structural !== 'fail' || $missed !== []) {
                return 'missed its planted '.implode(', ', $missed ?: $trips).' (structural '.($structural ?? 'not recorded').')';
            }
            if ($extra !== []) {
                return 'also failed on '.implode(', ', $extra).', which it does not plant';
            }

            return null;
        }

        if ($structural !== 'pass') {
            return 'plants a semantic defect only, but failed structurally'.($fired !== [] ? ' on '.implode(', ', $fired) : ' (structural '.($structural ?? 'not recorded').')');
        }
        if ($judged === JudgingPolicy::FULL
            && (($lane['semantic'] ?? null) !== 'fail' || ! in_array($plant['gate'], $lane['gates_hit'] ?? [], true))) {
            return "the reviewer missed its planted {$plant['gate']} (semantic ".($lane['semantic'] ?? 'not recorded').')';
        }

        return null;
    }
}
