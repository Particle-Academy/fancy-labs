<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/** Calibration is an ordinary approved run, never a private model loop. */
final class SiteReviewerProof
{
    public function queue(int $repeat = 3, bool $images = true, bool $refined = true, int $referenceVersion = 3): array
    {
        if ($repeat < 3 || $repeat > 10) {
            throw new InvalidArgumentException('Premium repeat count must be between 3 and 10.');
        }
        if (! in_array($referenceVersion, [1, 2, 3], true)) {
            throw new InvalidArgumentException('Unknown image reference version.');
        }
        $test = (new LabTests)->findBySlug($images ? ReferencePages::IMAGE_BRIEF : ReferencePages::BRIEF);
        if ($test === null) {
            throw new InvalidArgumentException('The reviewer proof brief is missing.');
        }
        if ($images && DB::table('site_asset_sets')->where('brief_digest', $test['digest'])->doesntExist()) {
            throw new InvalidArgumentException('Import the reviewed image set before queuing image calibration.');
        }
        $version = $images && $refined ? $referenceVersion : 1;
        $specimens = match ($version) {
            3 => ImageReferencePagesV3::specimens(),
            2 => RefinedReferencePages::specimens(),
            default => ReferencePages::specimens($images),
        };
        $references = [...array_fill(0, $repeat, 'premium'), 'plain', ...array_keys($specimens)];
        if ($version > 1) {
            $references = array_map(static fn (string $name): string => $name.'-v'.$version, $references);
        }

        return (new LabRuns)->queueConfigurations($test['id'], array_map(static fn (string $reference): array => [
            'runtime' => 'php', 'builder' => 'reference', 'reference' => $reference,
        ], $references));
    }

    public function inspect(int $runId): array
    {
        $run = (new LabRuns)->find($runId);
        $test = (new LabTests)->find((int) $run['test_id']);
        $images = $test['slug'] === ReferencePages::IMAGE_BRIEF;
        $first = $run['lanes'][0]['reference'] ?? '';
        $version = str_ends_with($first, '-v3') ? 3 : (str_ends_with($first, '-v2') ? 2 : 1);
        $versioned = static fn (string $name): string => $version > 1 ? $name.'-v'.$version : $name;
        $specimens = match ($version) {
            3 => ImageReferencePagesV3::specimens(),
            2 => RefinedReferencePages::specimens(),
            default => ReferencePages::specimens($images),
        };
        $counts = [];
        foreach ($run['lanes'] as $lane) {
            if ($lane['builder'] !== 'reference' || $lane['runtime'] !== 'php') {
                return $this->result('failed', ['configuration' => ['ok' => false, 'why' => 'Every proof lane must be a PHP reference.']]);
            }
            $counts[$lane['reference']] = ($counts[$lane['reference']] ?? 0) + 1;
        }
        $expected = [$versioned('premium') => $counts[$versioned('premium')] ?? 0, $versioned('plain') => 1,
            ...array_fill_keys(array_map($versioned, array_keys($specimens)), 1)];
        ksort($counts);
        ksort($expected);
        if ($run['lab'] !== 'sites' || ! in_array($test['slug'], [ReferencePages::BRIEF, ReferencePages::IMAGE_BRIEF], true) || $run['test_id'] !== $test['id'] || $run['digest'] !== $test['digest']
            || ($version > 1 && ! $images) || $expected[$versioned('premium')] < 3 || $expected[$versioned('premium')] > 10 || $counts !== $expected) {
            return $this->result('failed', ['configuration' => ['ok' => false, 'why' => 'Need the approved proof brief, at least three premium repeats, plain and every single-defect specimen.']]);
        }
        foreach ($run['lanes'] as $lane) {
            if (in_array($lane['status'], ['queued', 'running'], true)) {
                return $this->result('pending', ['queue' => ['ok' => false, 'why' => 'The normal lane queue has not settled.']]);
            }
        }
        $verdicts = [];
        $premiumImages = [];
        $identity = null;
        foreach ($run['lanes'] as $lane) {
            try {
                $review = RecordedSiteReview::fromLane($lane);
            } catch (InvalidArgumentException|UnexpectedValueException) {
                return $this->result('failed', ['evidence' => ['ok' => false, 'why' => 'Lane '.$lane['id'].' lacks a valid review and its three preserved captures.']]);
            }
            $fingerprint = json_encode([$lane['stack'], $lane['report']['site']['review_model'] ?? null], JSON_THROW_ON_ERROR);
            $identity ??= $fingerprint;
            if ($identity !== $fingerprint) {
                return $this->result('failed', ['provenance' => ['ok' => false, 'why' => 'All proof lanes must use the same package versions, guide and reviewer model.']]);
            }
            $name = $version > 1 ? substr($lane['reference'], 0, -3) : $lane['reference'];
            $verdicts[$name][] = $review;
            if ($name === 'premium') {
                $premiumImages[] = array_column($lane['report']['captures'], 'sha256');
            }
        }
        $premium = $verdicts['premium'];
        $scores = array_map(static fn (SiteVerdict $v): float => $v->score(), $premium);
        $mean = array_sum($scores) / count($scores);
        $spread = max($scores) - min($scores);
        $premiumOk = $spread <= 5 && count(array_filter($premium, static fn (SiteVerdict $v): bool => $v->professional() === true)) === count($premium);
        foreach ($premiumImages as $hashes) {
            $premiumOk = $premiumOk && $hashes === $premiumImages[0];
        }
        $checks = ['premium' => ['ok' => $premiumOk,
            'why' => sprintf('Mean %.1f; spread %.1f; need every repeat professional, spread <=5 and identical images at each width.', $mean, $spread)]];
        $plain = $verdicts['plain'][0];
        $checks['plain'] = ['ok' => $plain->dimensions['visual_design'] < 80 && $plain->score() < $mean && $plain->professional() === false,
            'why' => 'Plain must fall below the visual bar and below the premium score.'];
        foreach ($specimens as $name => $specimen) {
            $v = $verdicts[$name][0];
            $hit = $specimen['gate'] !== null
                ? in_array($specimen['gate'], $v->gatesHit, true)
                : $v->dimensions[$specimen['low']] < 80;
            $lane = collect($run['lanes'])->firstWhere('reference', $versioned($name));
            $codeHit = $specimen['check'] === null || in_array($specimen['check'], array_column($lane['report']['checks'] ?? [], 'code'), true);
            $checks[$name] = ['ok' => $hit && $codeHit && $v->score() < $mean,
                'why' => 'Must detect its expected gate or low dimension, preserve the expected code check, and score below premium.'];
        }

        return $this->result(count(array_filter($checks, static fn (array $c): bool => ! $c['ok'])) === 0 ? 'passed' : 'failed', $checks);
    }

    private function result(string $state, array $checks): array
    {
        return ['state' => $state, 'checks' => $checks];
    }
}
