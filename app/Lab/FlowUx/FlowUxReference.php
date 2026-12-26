<?php

declare(strict_types=1);

namespace App\Lab\FlowUx;

use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** One reviewed definition; never a waiver for model lanes or graph checks. */
final class FlowUxReference
{
    public const NAME = 'flow-ux-v1';

    public const APPROVED_DIGEST = '204cc90f853d48ac0e127e619f5bfc366c5aacf61a403f55ce1fda897eb98b7d';

    /** Configuration/approval matching, not permission to execute a draft. */
    public static function matches(array $test, array $lane): bool
    {
        if (($lane['runtime'] ?? null) !== 'node' || ($lane['builder'] ?? null) !== 'reference'
            || ! array_key_exists('model', $lane) || $lane['model'] !== null || ($lane['reference'] ?? null) !== self::NAME) {
            return false;
        }
        foreach (['lab', 'title', 'brief', 'structural', 'semantic', 'kind', 'must_use_kinds', 'expects_pause', 'reference_ids', 'digest'] as $field) {
            if (! array_key_exists($field, $test)) {
                return false;
            }
        }
        if (! is_array($test['must_use_kinds']) || ! is_array($test['reference_ids'])
            || (isset($test['input']) && ! is_array($test['input']))) {
            return false;
        }
        try {
            return $test['digest'] === self::APPROVED_DIGEST && LabTests::specOf($test)->digest() === self::APPROVED_DIGEST;
        } catch (Throwable) {
            return false;
        }
    }

    public static function accepts(array $test, array $lane): bool
    {
        return self::refusal($test, $lane) === null;
    }

    /** Re-read approval and words; stale objects cannot grant execution. */
    public static function refusal(array $test, array $lane): ?string
    {
        $why = 'Flow UX requires its exact reviewed approved definition and Node reference lane.';
        if (! self::matches($test, $lane) || ($test['status'] ?? null) !== LabTests::STATUS_APPROVED
            || ! is_int($test['id'] ?? null) || $test['id'] < 1) {
            return $why;
        }
        $ids = DB::table('lab_tests')->where('status', LabTests::STATUS_APPROVED)->where('digest', self::APPROVED_DIGEST)
            ->orderBy('id')->limit(2)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        if (count($ids) > 1) {
            return 'Duplicate approved Flow UX definitions share the reviewed digest; execution refused.';
        }
        if ($ids !== [$test['id']]) {
            return $why;
        }
        $stored = (new LabTests)->find($test['id']);

        return $stored['status'] === LabTests::STATUS_APPROVED && self::matches($stored, $lane) ? null : $why;
    }

    public static function assertTest(LabTest $test, array $lane): void
    {
        $row = ['id' => $test->testId, 'status' => $test->status, 'digest' => $test->digest,
            'lab' => $test->lab, 'title' => $test->title, 'brief' => $test->brief, 'structural' => $test->structural,
            'semantic' => $test->semantic, 'kind' => $test->kind, 'must_use_kinds' => $test->mustUseKinds,
            'expects_pause' => $test->expectsPause, 'reference_ids' => $test->referenceIds, 'input' => $test->input];
        if (($why = self::refusal($row, $lane)) !== null) {
            throw new RuntimeException($why);
        }
    }

    public static function graph(): array
    {
        foreach (require database_path('data/builtin_tests.php') as $test) {
            if ($test['slug'] === 'batch-scoring') {
                return $test['reference_graph'];
            }
        }
        throw new RuntimeException('The committed batch-scoring reference is missing.');
    }
}
