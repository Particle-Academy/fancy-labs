<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/** Independent expectations over real HTTP observations and the final private SQLite state. */
final class TeachersAidChecks implements PackageChecks
{
    public const REPO = 'teachers-aid';

    public const NAME = 'particle-academy/teachers-aid';

    public const REFERENCE = 'teachers-aid-v1';

    public const SLUG = 'teachers-aid-host-v1';

    public const STEPS = ['normal-turn', 'reviewed-apply', 'unfinished-endings', 'proposal-refusal', 'legacy-reply', 'own-execution', 'host-boots', 'versions'];

    public const BAD_ENDINGS = ['refusal' => 'refusal', 'content-filter' => 'content-filter', 'length' => 'length', 'pause' => 'pause',
        'error' => 'error', 'other' => 'other', 'unknown' => 'unknown', 'empty' => '', 'future' => 'future-ending'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'scripted turns propose without writing, explicit review applies a draft, unfinished endings keep earlier proposals without executing attached calls, old saved replies remain ordinary and invalid proposals are refused.';
    }

    public static function plan(string $title, string $ref): array
    {
        return ['operations' => [['action' => 'create', 'entity' => 'course', 'attributes' => ['title' => $title], 'ref' => $ref]],
            'summary' => ['create course' => 1], 'count' => 1];
    }

    public static function evaluate(array $run): array
    {
        $book = new StepBook(self::STEPS, []);
        $normal = self::plan('Normal reviewed course', 'normal-course');
        $pending = self::plan('Pending course', 'pending-course');
        $rows = [];
        if ($book->unknownWhenInvisible($run, array_slice(self::STEPS, 0, 5))) {
            if (($o = self::body($book, 'reviewed-apply', 'apply', $run['live']['apply'] ?? null, 201)) !== null) {
                $rows = $o['rows'] ?? null;
                if (! is_array($rows) || count($rows) !== 1 || ! is_int($rows[0]['id'] ?? null) || $rows[0]['id'] < 1
                    || ($rows[0]['title'] ?? null) !== 'Normal reviewed course' || ($rows[0]['is_published'] ?? null) !== false) {
                    $book->problem('reviewed-apply', 'explicit apply did not save exactly one unpublished course with the proposed title');
                    $rows = [];
                }
                $book->is('reviewed-apply', 'refs', $o['refs']['normal-course'] ?? null, $rows[0]['id'] ?? null, 'the reference names the saved row');
                $book->is('reviewed-apply', 'writes', $o['business_writes'] ?? null, 1, 'one business write was observed');
                $book->is('reviewed-apply', 'state', $o['state'] ?? null, 'applied', 'the separately reviewed plan is applied');
                $book->is('reviewed-apply', 'SQL', $run['sqlite']['courses'] ?? null, $rows, 'the independent final SQL read agrees');
                $book->is('reviewed-apply', 'SQL plan state', $run['sqlite']['normal_state'] ?? null, 'applied', 'the saved plan was applied');
            }
            if (($o = self::body($book, 'reviewed-apply', 'without review', $run['live']['no_review'] ?? null, 403)) !== null) {
                $book->is('reviewed-apply', 'unapproved rows', $o['rows'] ?? null, [], 'nothing was applied before review');
                $book->is('reviewed-apply', 'unapproved writes', $o['business_writes'] ?? null, 0, 'no business write preceded review');
            }
            if (($o = self::body($book, 'normal-turn', 'normal', $run['live']['normal'] ?? null)) !== null) {
                self::turn($book, 'normal-turn', $o, $normal, [], 2, 1);
                self::completed($book, 'normal-turn', is_array($o['turn'] ?? null) ? $o['turn'] : []);
                $book->is('normal-turn', 'saved plan', $o['case_after'] ?? null, 1, 'the completed proposal can wait for review');
                $book->is('normal-turn', 'SQL reply count', $run['sqlite']['cases']['normal'] ?? null, 1, 'SQL contains exactly the completed proposal');
                if (! is_int($o['turn_id'] ?? null) || $o['turn_id'] < 1) {
                    $book->problem('normal-turn', 'there is no saved plan to review separately');
                }
            }
            $cases = $run['live']['unfinished'] ?? null;
            $book->look('unfinished-endings');
            $expectedCases = ['normal', 'refused', 'legacy', ...array_map(static fn (string $id): string => 'bad-'.$id, array_keys(self::BAD_ENDINGS))];
            $actualCases = is_array($run['sqlite']['cases'] ?? null) ? array_keys($run['sqlite']['cases']) : [];
            sort($expectedCases);
            sort($actualCases);
            $book->is('unfinished-endings', 'SQL case inventory', $actualCases, $expectedCases, 'no unexpected saved reply exists');
            if (! is_array($cases) || array_diff(array_keys($cases), array_keys(self::BAD_ENDINGS)) !== []
                || array_diff(array_keys(self::BAD_ENDINGS), array_keys($cases)) !== []) {
                $book->problem('unfinished-endings', 'the exact nine ending cases were not all captured, or an unexpected one appeared');
            }
            foreach (self::BAD_ENDINGS as $id => $reason) {
                if (($o = self::body($book, 'unfinished-endings', $id, $cases[$id] ?? null)) === null) {
                    continue;
                }
                self::turn($book, 'unfinished-endings', $o, $pending, $rows, 2, 1);
                $turn = is_array($o['turn'] ?? null) ? $o['turn'] : [];
                $book->is('unfinished-endings', $id.' completion', $turn['completed'] ?? null, false, 'this response is explicitly unfinished');
                $book->is('unfinished-endings', $id.' reason', $turn['finish_reason'] ?? null, $reason, 'the actual ending is kept');
                if (! is_string($turn['reply'] ?? null) || ! str_contains(strtolower($turn['reply']), 'unfinished')
                    || str_contains($turn['reply'], 'Partial provider reply.')) {
                    $book->problem('unfinished-endings', $id.' presents partial text instead of a clear unfinished notice');
                }
                $book->is('unfinished-endings', $id.' saved reply', $o['case_after'] ?? null, 0, 'an unfinished reply was not saved as completed');
                $book->is('unfinished-endings', $id.' saved id', $o['turn_id'] ?? null, null, 'there is no completed saved reply');
                $book->is('unfinished-endings', $id.' SQL', $run['sqlite']['cases']['bad-'.$id] ?? null, 0, 'the independent SQL read contains no completed reply for this case');
            }
            if (($o = self::body($book, 'proposal-refusal', 'refused', $run['live']['refused'] ?? null)) !== null) {
                self::turn($book, 'proposal-refusal', $o, $pending, $rows, 3, 2);
                self::completed($book, 'proposal-refusal', is_array($o['turn'] ?? null) ? $o['turn'] : []);
                $refusal = is_array($o['tool_calls'][1] ?? null) ? $o['tool_calls'][1] : [];
                if (($refusal['name'] ?? null) !== 'propose_create' || ! is_string($refusal['result'] ?? null) || ! str_starts_with($refusal['result'], 'Refused:')) {
                    $book->problem('proposal-refusal', 'the selected tool did not refuse the unconfigured entity');
                }
                $book->is('proposal-refusal', 'saved pending plan', $o['case_after'] ?? null, 1, 'the earlier proposal stays pending');
                $book->is('proposal-refusal', 'SQL reply count', $run['sqlite']['cases']['refused'] ?? null, 1, 'SQL contains exactly the retained proposal');
            }
            if (($o = self::body($book, 'legacy-reply', 'saved reply', $run['live']['legacy'] ?? null)) !== null) {
                $saved = $o['saved'] ?? null;
                $wire = $o['wire'] ?? null;
                if (! is_array($saved) || ! is_array($wire) || ($saved['reply'] ?? null) !== 'An answer saved before finish metadata.'
                    || array_key_exists('completed', $saved) || array_key_exists('finish_reason', $saved)
                    || array_key_exists('completed', $wire) || array_key_exists('finish_reason', $wire)) {
                    $book->problem('legacy-reply', 'the stored legacy shape was missing or acquired completion metadata');
                }
                $book->is('legacy-reply', 'round trip', $wire, $saved, 'rebuilding the stored reply changes no data');
                $book->is('legacy-reply', 'completion', $o['completed'] ?? null, true, 'missing metadata remains ordinary');
                $book->is('legacy-reply', 'display', $o['display'] ?? null, 'ordinary', 'the old reply is not shown as unfinished');
                $book->is('legacy-reply', 'writes', $o['business_writes'] ?? null, 0, 'reading an old reply writes nothing');
                $book->is('legacy-reply', 'SQL reply count', $run['sqlite']['cases']['legacy'] ?? null, 1, 'the saved legacy reply was neither removed nor duplicated');
            }
        }
        $book->look('own-execution');
        $execution = $run['execution'] ?? [];
        $counts = $execution['per_kind'] ?? null;
        $validCounts = is_array($counts) && array_keys($counts) === ['apply', 'legacy', 'respond', 'tool']
            && array_filter($counts, static fn (mixed $value): bool => ! is_int($value) || $value < 0) === [];
        if (($execution['kinds'] ?? null) !== ['apply', 'legacy', 'respond', 'tool'] || ! $validCounts
            || ! is_int($execution['records'] ?? null) || array_sum($counts) !== $execution['records']) {
            $book->problem('own-execution', 'the selected method-return witness inventory is absent or inconsistent');
        }
        foreach (['apply', 'legacy', 'respond', 'tool'] as $kind) {
            if (! is_int($execution['per_kind'][$kind] ?? null) || $execution['per_kind'][$kind] < 1) {
                $book->problem('own-execution', 'selected code never returned from '.$kind);
            }
        }
        $book->hostBoots($run);
        $book->versions($run, self::REPO);
        $errors = StepBook::errors($run);
        if (($run['driver_exits'] ?? null) !== ['live' => 0, 'inproc' => 0]) {
            $errors[] = 'The original HTTP and version drivers did not both exit successfully.';
        }

        return $book->result($errors);
    }

    private static function body(StepBook $book, string $step, string $id, mixed $response, int $status = 200): ?array
    {
        if (($raw = $book->live($step, $id, $response)) === null) {
            return null;
        }
        $book->is($step, $id.' status', $raw['status'] ?? null, $status, 'the real route has the expected status');
        $body = is_string($raw['body'] ?? null) ? json_decode($raw['body'], true) : null;
        if (! is_array($body) || array_is_list($body)) {
            $book->problem($step, $id.' did not return a JSON object');

            return null;
        }

        return $body;
    }

    private static function turn(StepBook $book, string $step, array $o, array $plan, array $rows, int $driverCalls, int $toolCalls): void
    {
        $turn = is_array($o['turn'] ?? null) ? $o['turn'] : [];
        $book->is($step, 'pending plan', self::semanticPlan($turn['plan'] ?? null), $plan, 'only the intended first proposal remains');
        $book->is($step, 'steps', $turn['steps'] ?? null, $driverCalls, 'the engine ran only the intended steps');
        $book->is($step, 'limit', $turn['hit_step_limit'] ?? null, false, 'the driver was not stopped by an unrelated loop limit');
        $book->is($step, 'driver calls', $o['driver_calls'] ?? null, $driverCalls, 'the engine did not retry or keep running');
        $book->is($step, 'business before', $o['business_before'] ?? null, $rows, 'the known business baseline was read');
        $book->is($step, 'business after', $o['business_after'] ?? null, $rows, 'proposing changed no business row');
        $book->is($step, 'business writes', $o['business_writes'] ?? null, 0, 'no business write ran, including a write later undone');
        $book->is($step, 'case before', $o['case_before'] ?? null, 0, 'this scenario began with no saved reply');
        foreach (['tool_calls' => $toolCalls, 'after_tools' => $toolCalls, 'before_calls' => $driverCalls] as $key => $count) {
            if (! is_array($o[$key] ?? null) || ! array_is_list($o[$key]) || count($o[$key]) !== $count) {
                $book->problem($step, $key.' did not contain exactly '.$count.' observations');
            }
        }
        $first = is_array($o['tool_calls'][0] ?? null) ? $o['tool_calls'][0] : [];
        $book->is($step, 'first tool', $first['name'] ?? null, 'propose_course', 'the real course tool ran');
        $book->is($step, 'first arguments', $first['arguments'] ?? null, $plan['operations'][0]['attributes'] + ['ref' => $plan['operations'][0]['ref']], 'the intended course was proposed');
        if (! is_string($first['result'] ?? null) || $first['result'] === '' || str_starts_with($first['result'], 'Refused:')) {
            $book->problem($step, 'the valid first proposal never returned successfully');
        }
        foreach (['before_calls', 'after_tools'] as $key) {
            foreach ((array) ($o[$key] ?? []) as $index => $snapshot) {
                if (! is_array($snapshot)) {
                    $book->problem($step, 'a step snapshot is malformed');

                    continue;
                }
                $expected = $key === 'before_calls' && $index === 0 ? ['operations' => [], 'summary' => [], 'count' => 0] : $plan;
                $book->is($step, $key.' plan '.$index, self::semanticPlan($snapshot['plan'] ?? null), $expected, 'each step has the exact pending plan');
                $book->is($step, $key.' rows '.$index, $snapshot['rows'] ?? null, $rows, 'every intermediate business snapshot is unchanged');
                $book->is($step, $key.' writes '.$index, $snapshot['business_writes'] ?? null, 0, 'no intermediate write was hidden');
            }
        }
    }

    private static function semanticPlan(mixed $plan): mixed
    {
        if (! is_array($plan) || ! is_array($plan['operations'] ?? null)) {
            return null;
        }
        $plan['operations'] = array_map(static fn (mixed $op): mixed => is_array($op) ? array_diff_key($op, ['description' => true]) : $op, $plan['operations']);

        return $plan;
    }

    private static function completed(StepBook $book, string $step, array $turn): void
    {
        $book->is($step, 'completion', $turn['completed'] ?? true, true, 'a normal or legacy-driver reply completes');
        if (array_key_exists('finish_reason', $turn)) {
            $book->is($step, 'normal ending', $turn['finish_reason'], 'stop', 'a reported normal ending is kept');
        }
    }
}
