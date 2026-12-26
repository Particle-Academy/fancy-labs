<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/**
 * Which lanes count toward a package's certificate, and which verdicts each must
 * pass. Recorded per package, each relaxation citing the owner's rulings.
 *
 * ## The default is FULL, every lane counted
 *
 * A lane counts only when it settled `clean`: structural AND semantic passed
 * (a control settles on its structural verdict alone, as RunLaneJob decides).
 * Every lane covers, model or reference. Every package not listed below is
 * judged this way.
 *
 * ## STRUCTURAL (owner, 2026-11-12, ForceTheQuestion q_37123c1a-e908-4139-b4ee-a2e3ef432db5)
 *
 * "fancy-cms is certified on STRUCTURAL checks plus the kit tests; Charlotte
 * keeps the full quality (semantic) bar." The `charlotte-website` model lanes
 * are judged on how well an AI designs a page, which is charlotte's job, not
 * the renderer's. Holding fancy-cms to it blocked a renderer release on a
 * design reviewer's opinion.
 *
 * Under STRUCTURAL a lane counts when it FINISHED (clean, failed or unjudged;
 * never cancelled, whose structural verdict may have been shown mid-run) and
 * its structural outcome is `pass`, whatever its semantic outcome. Nothing else
 * relaxes: the same commit match, the latest run still decides, and known-red
 * briefs are held exactly as before.
 *
 * ## Model lanes EXCLUDED (owner, 2026-11-13, ForceTheQuestion q_67be4e16-25d4-475f-bf7e-b661e505714a)
 *
 * "fancy-cms is certified on the zero-paid kit tests plus test-39's REFERENCE
 * lanes only. Paid model lanes (Charlotte building pages) judge Charlotte
 * alone, and never count toward fancy-cms." Extends q_37123c1a.
 *
 * A model lane is one whose builder calls a model (`builder = model`, shown as
 * `php:claude-*`). For a package that excludes them, such a lane is invisible:
 * it does not make a test cover the package, it is not required to pass, and a
 * run that held nothing else is not a run of that test for this package. A
 * test whose configured lanes are ALL model lanes is not in the package's plan
 * at all, even when a covering benchmark holds it. Reference and kit lanes count
 * as before, judged by `judged`.
 *
 * ## SCORED, charlotte (owner, 2026-11-15, ForceTheQuestion q_f70eadc9-26a2-4fb1-850d-8a03812e4093)
 *
 * "Release bar = finished and scored." This supersedes q_37123c1a's "Charlotte
 * keeps the full quality bar" for certification only: the professional bar (85
 * overall, 80 visual, 80 responsive) stays the lab's quality TARGET, recorded and
 * shown on every lane, and no longer gates a charlotte release. No page had
 * reached it (best 82.9), so the full bar held a consumer release on a target.
 *
 * Under SCORED a MODEL lane passes when it FINISHED (clean or failed; never
 * cancelled), its structural outcome is `pass`, and the judge SCORED it (a
 * semantic verdict of pass or fail; `unknown` or none is not scored). Every other
 * lane (references, controls) passes on its structural outcome, as under
 * STRUCTURAL, and specimens are judged as under STRUCTURAL (Specimens).
 *
 * `excluded_models` lanes never count, exactly as EXCLUDED model lanes do, but
 * only for those model ids (exact match). charlotte excludes `claude-sonnet-5`:
 * sixteen charlotte-website briefs only ever had a Sonnet 5 lane, the superseded
 * model, and are certified on their reference lanes (structurally) or leave the
 * plan when they have none.
 *
 * Keyed by REPO name, like CertifiedPackages. Adding an entry is an owner
 * decision: cite the rulings, the date and the reason, and the certificate and
 * the coverage table say so.
 */
final class JudgingPolicy
{
    public const FULL = 'full';

    public const STRUCTURAL = 'structural';

    /** Finished, structural pass, and scored by the judge, whatever the score (charlotte, q_f70eadc9). */
    public const SCORED = 'scored';

    /** Model-lane statuses whose lane finished and was judged (SCORED); `unjudged` was not scored. */
    public const SCORED_STATUSES = ['clean', 'failed'];

    /** Semantic outcomes that mean the judge scored the page. */
    public const SCORED_SEMANTIC = ['pass', 'fail'];

    /** Model lanes count toward the package (the default). */
    public const COUNTED = 'counted';

    /** Model lanes never count toward the package: coverage nor requirement. */
    public const EXCLUDED = 'excluded';

    /** Lane statuses that mean the lane finished and its verdicts are final. */
    public const FINISHED = ['clean', 'failed', 'unjudged'];

    /**
     * `ruling` is the ruling behind `judged` (kept as the certificate's
     * `judged_ruling`); `rulings` is every ruling the policy rests on, in order.
     *
     * @var array<string, array{judged:string, model_lanes:string, excluded_models?:list<string>, ruling:string, rulings:list<string>, decided:string, reason:string}>
     */
    private const POLICIES = [
        'charlotte' => [
            'judged' => self::SCORED,
            'model_lanes' => self::COUNTED,
            'excluded_models' => ['claude-sonnet-5'],
            'ruling' => 'q_f70eadc9-26a2-4fb1-850d-8a03812e4093',
            'rulings' => ['q_f70eadc9-26a2-4fb1-850d-8a03812e4093'],
            'decided' => '2026-11-15',
            'reason' => 'charlotte releases on pages that were built, passed their structural checks and were scored by the judge; the professional bar (85/80/80) stays the quality target, shown and never gating. Sonnet 5 lanes (the superseded model) are excluded; briefs that only had one certify on their reference lanes.',
        ],
        'fancy-cms' => [
            'judged' => self::STRUCTURAL,
            'model_lanes' => self::EXCLUDED,
            'ruling' => 'q_37123c1a-e908-4139-b4ee-a2e3ef432db5',
            'rulings' => ['q_37123c1a-e908-4139-b4ee-a2e3ef432db5', 'q_67be4e16-25d4-475f-bf7e-b661e505714a'],
            'decided' => '2026-11-13',
            'reason' => 'fancy-cms is certified on structural checks of the zero-paid kit tests and the reference lanes only; paid model lanes (charlotte building pages) judge charlotte alone. A renderer release must not wait on how well an AI designs a page.',
        ],
    ];

    /** @return array<string, array{judged:string, model_lanes:string, excluded_models:list<string>, ruling:string, rulings:list<string>, decided:string, reason:string}> */
    public static function all(): array
    {
        return array_map(static fn (array $p): array => $p + ['excluded_models' => []], self::POLICIES);
    }

    /** @return array{judged:string, model_lanes:string, excluded_models:list<string>, ruling:?string, rulings:list<string>, decided:?string, reason:?string} */
    public static function for(string $package): array
    {
        return isset(self::POLICIES[$package])
            ? self::POLICIES[$package] + ['excluded_models' => []]
            : ['judged' => self::FULL, 'model_lanes' => self::COUNTED, 'excluded_models' => [], 'ruling' => null, 'rulings' => [], 'decided' => null, 'reason' => null];
    }

    /** The model-lanes column as one line: `counted`, `excluded`, or `counted (excludes <ids>)`. */
    public static function modelLanesLabel(string $package): string
    {
        $policy = self::for($package);

        return $policy['model_lanes'] === self::COUNTED && $policy['excluded_models'] !== []
            ? self::COUNTED.' (excludes '.implode(', ', $policy['excluded_models']).')'
            : $policy['model_lanes'];
    }

    /** Whether model lanes are excluded from this package's coverage and requirements. */
    public static function excludesModelLanes(string $package): bool
    {
        return self::for($package)['model_lanes'] === self::EXCLUDED;
    }

    /**
     * Whether a lane counts toward this package at all (before its verdicts).
     *
     * @param  array{builder:?string, model?:?string}  $lane
     */
    public static function counts(string $package, array $lane): bool
    {
        if (($lane['builder'] ?? null) !== 'model') {
            return true;
        }

        return ! self::excludesModelLanes($package)
            && ! in_array($lane['model'] ?? null, self::for($package)['excluded_models'], true);
    }

    /**
     * Whether one settled lane counts as passed under this package's policy.
     *
     * @param  array{status:string, structural?:?string, specimen?:?array<string,mixed>}  $lane
     */
    public static function passes(string $package, array $lane): bool
    {
        // A specimen passes when exactly its planted defect was caught, for
        // every package (Specimens); only a semantic-only plant reads `judged`.
        if (($lane['specimen'] ?? null) !== null) {
            return Specimens::refusal(self::for($package)['judged'], $lane) === null;
        }

        $judged = self::for($package)['judged'];

        if ($judged === self::SCORED && ($lane['builder'] ?? null) === 'model') {
            // Built, structurally sound and scored; the score itself never gates (q_f70eadc9).
            return in_array($lane['status'], self::SCORED_STATUSES, true)
                && ($lane['structural'] ?? null) === 'pass'
                && in_array($lane['semantic'] ?? null, self::SCORED_SEMANTIC, true);
        }

        if ($judged === self::STRUCTURAL || $judged === self::SCORED) {
            return in_array($lane['status'], self::FINISHED, true) && ($lane['structural'] ?? null) === 'pass';
        }

        return $lane['status'] === 'clean';
    }

    /** The verdict policy as one line, with every ruling, for the coverage table (CLI and page). */
    public static function label(string $package): string
    {
        $policy = self::for($package);

        return $policy['rulings'] === [] ? $policy['judged'] : $policy['judged'].' ('.implode(', ', $policy['rulings']).')';
    }
}
