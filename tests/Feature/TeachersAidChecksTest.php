<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\TeachersAidChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Hand-written contract observations, never native candidate evidence. */
final class TeachersAidChecksTest extends TestCase
{
    public function test_the_complete_consumer_contract_passes_every_check(): void
    {
        $result = TeachersAidChecks::evaluate(self::packed(self::good()));
        $this->assertSame([], $result['failures']);
        $this->assertSame(TeachersAidChecks::STEPS, array_column($result['steps'], 'call'));
        $this->assertNotContains(false, array_column($result['steps'], 'pass'));
    }

    public static function defects(): array
    {
        return [
            'turn route failed' => ['normal-turn', ['live', 'normal', 'status'], 500],
            'no proposal' => ['normal-turn', ['live', 'normal', 'body', 'turn', 'plan', 'count'], 0],
            'proposal already wrote' => ['normal-turn', ['live', 'normal', 'body', 'business_writes'], 1],
            'duplicate tool dispatch' => ['normal-turn', ['live', 'normal', 'body', 'tool_calls', 1], ['name' => 'propose_course', 'result' => 'Proposed twice']],
            'normal turn retried' => ['normal-turn', ['live', 'normal', 'body', 'driver_calls'], 3],
            'unapproved apply accepted' => ['reviewed-apply', ['live', 'no_review', 'status'], 201],
            'apply wrote nothing' => ['reviewed-apply', ['live', 'apply', 'body', 'rows'], []],
            'apply published' => ['reviewed-apply', ['live', 'apply', 'body', 'rows', 0, 'is_published'], true],
            'sql row differs' => ['reviewed-apply', ['sqlite', 'courses', 0, 'title'], 'Another course'],
            'extra saved reply' => ['unfinished-endings', ['sqlite', 'cases', 'unexpected'], 1],
            'duplicate normal reply' => ['normal-turn', ['sqlite', 'cases', 'normal'], 2],
            'refusal became completed' => ['unfinished-endings', ['live', 'unfinished', 'refusal', 'body', 'turn', 'completed'], true],
            'wrong ending retained' => ['unfinished-endings', ['live', 'unfinished', 'length', 'body', 'turn', 'finish_reason'], 'stop'],
            'prior proposal discarded' => ['unfinished-endings', ['live', 'unfinished', 'other', 'body', 'turn', 'plan', 'operations'], []],
            'bad reply ran tool' => ['unfinished-endings', ['live', 'unfinished', 'content-filter', 'body', 'tool_calls', 1], ['name' => 'propose_course', 'result' => 'Proposed anyway']],
            'bad reply retried' => ['unfinished-endings', ['live', 'unfinished', 'error', 'body', 'driver_calls'], 3],
            'partial answer displayed' => ['unfinished-endings', ['live', 'unfinished', 'unknown', 'body', 'turn', 'reply'], 'Partial provider reply.'],
            'unfinished business write' => ['unfinished-endings', ['live', 'unfinished', 'pause', 'body', 'business_writes'], 1],
            'unfinished reply saved as ordinary' => ['unfinished-endings', ['live', 'unfinished', 'empty', 'body', 'case_after'], 1],
            'pending plan changed before return' => ['unfinished-endings', ['live', 'unfinished', 'future', 'body', 'before_calls', 1, 'plan', 'count'], 2],
            'missing ending case' => ['unfinished-endings', ['live', 'unfinished', 'pause'], null],
            'unexpected ending case' => ['unfinished-endings', ['live', 'unfinished', 'extra'], ['status' => 200, 'body' => []]],
            'refused proposal accepted' => ['proposal-refusal', ['live', 'refused', 'body', 'tool_calls', 1, 'result'], 'Proposed: outside entity'],
            'refused proposal appended' => ['proposal-refusal', ['live', 'refused', 'body', 'turn', 'plan', 'count'], 2],
            'refusal wrote a row' => ['proposal-refusal', ['live', 'refused', 'body', 'business_writes'], 1],
            'legacy marked unfinished' => ['legacy-reply', ['live', 'legacy', 'body', 'display'], 'unfinished'],
            'legacy reply changed' => ['legacy-reply', ['live', 'legacy', 'body', 'wire', 'reply'], 'Changed old reply'],
            'legacy gained false flag' => ['legacy-reply', ['live', 'legacy', 'body', 'wire', 'completed'], false],
            'imports only' => ['own-execution', ['execution', 'kinds'], []],
            'applier never executed' => ['own-execution', ['execution', 'per_kind', 'apply'], 0],
            'malformed execution count' => ['own-execution', ['execution', 'per_kind', 'apply'], []],
            'malformed turn body' => ['normal-turn', ['live', 'normal', 'body', 'turn'], 4],
            'malformed tool observation' => ['normal-turn', ['live', 'normal', 'body', 'tool_calls', 0], 'not a tool record'],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_broken_promise_fails_its_check(string $check, array $path, mixed $value): void
    {
        $run = self::good();
        $at = &$run;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertContains($check, array_column(TeachersAidChecks::evaluate(self::packed($run))['failures'], 'check'));
    }

    public function test_missing_capture_or_nonzero_drivers_cannot_pass(): void
    {
        $this->assertNotEmpty(TeachersAidChecks::evaluate([])['failures']);
        $run = self::good();
        $run['driver_exits']['live'] = 7;
        $this->assertContains('capture', array_column(TeachersAidChecks::evaluate(self::packed($run))['failures'], 'check'));
        $run = self::good();
        $run['errors'] = ['A driver failed after plausible output.'];
        $this->assertContains('capture', array_column(TeachersAidChecks::evaluate(self::packed($run))['failures'], 'check'));
    }

    private static function plan(string $title, string $ref): array
    {
        return ['operations' => [['action' => 'create', 'entity' => 'course', 'attributes' => ['title' => $title], 'ref' => $ref]],
            'summary' => ['create course' => 1], 'count' => 1];
    }

    private static function observation(string $scenario, array $plan, array $rows): array
    {
        return ['status' => 200, 'body' => ['scenario' => $scenario, 'turn_id' => 1,
            'turn' => ['reply' => 'Ready for review.', 'completed' => true, 'finish_reason' => 'stop', 'steps' => 2, 'hit_step_limit' => false, 'plan' => $plan],
            'driver_calls' => 2, 'tool_calls' => [['name' => 'propose_course', 'arguments' => $plan['operations'][0]['attributes'] + ['ref' => $plan['operations'][0]['ref']], 'result' => 'Proposed: create course']],
            'before_calls' => [['plan' => ['operations' => [], 'summary' => [], 'count' => 0], 'rows' => $rows, 'business_writes' => 0], ['plan' => $plan, 'rows' => $rows, 'business_writes' => 0]],
            'after_tools' => [['plan' => $plan, 'rows' => $rows, 'business_writes' => 0]],
            'business_before' => $rows, 'business_after' => $rows, 'business_writes' => 0, 'case_before' => 0, 'case_after' => 1]];
    }

    private static function good(): array
    {
        $rows = [['id' => 1, 'title' => 'Normal reviewed course', 'is_published' => false]];
        $normal = self::observation('normal', self::plan('Normal reviewed course', 'normal-course'), []);
        $pending = self::plan('Pending course', 'pending-course');
        $unfinished = [];
        $cases = ['normal' => 1, 'refused' => 1, 'legacy' => 1];
        foreach (['refusal' => 'refusal', 'content-filter' => 'content-filter', 'length' => 'length', 'pause' => 'pause', 'error' => 'error', 'other' => 'other', 'unknown' => 'unknown', 'empty' => '', 'future' => 'future-ending'] as $id => $reason) {
            $capture = self::observation('bad-'.$id, $pending, $rows);
            $capture['body']['turn']['reply'] = 'This turn is unfinished: the provider did not complete its response.';
            $capture['body']['turn']['completed'] = false;
            $capture['body']['turn']['finish_reason'] = $reason;
            $capture['body']['turn_id'] = null;
            $capture['body']['case_after'] = 0;
            $unfinished[$id] = $capture;
            $cases['bad-'.$id] = 0;
        }
        $refused = self::observation('refused', $pending, $rows);
        $refused['body']['driver_calls'] = 3;
        $refused['body']['turn']['steps'] = 3;
        $refused['body']['tool_calls'][] = ['name' => 'propose_create', 'arguments' => ['entity' => 'outside', 'attributes' => ['title' => 'Must be refused']], 'result' => 'Refused: unknown entity outside'];
        $refused['body']['before_calls'][] = $refused['body']['before_calls'][1];
        $refused['body']['after_tools'][] = $refused['body']['after_tools'][0];
        $saved = ['reply' => 'An answer saved before finish metadata.', 'plan' => ['operations' => [], 'summary' => [], 'count' => 0], 'steps' => 1, 'hit_step_limit' => false];

        return ['fixture_visible' => true, 'host_boots' => ['status' => 200, 'health_page' => true], 'driver_exits' => ['live' => 0, 'inproc' => 0],
            'inproc' => ['versions' => ['teachers-aid' => ['installed' => true, 'changelog' => '0.3.0']]],
            'live' => ['normal' => $normal, 'no_review' => ['status' => 403, 'body' => ['rows' => [], 'business_writes' => 0]],
                'apply' => ['status' => 201, 'body' => ['refs' => ['normal-course' => 1], 'rows' => $rows, 'business_writes' => 1, 'state' => 'applied']],
                'unfinished' => $unfinished, 'refused' => $refused,
                'legacy' => ['status' => 200, 'body' => ['saved' => $saved, 'wire' => $saved, 'completed' => true, 'display' => 'ordinary', 'business_writes' => 0]]],
            'sqlite' => ['courses' => $rows, 'cases' => $cases, 'normal_state' => 'applied'],
            'execution' => ['kinds' => ['apply', 'legacy', 'respond', 'tool'], 'per_kind' => ['apply' => 1, 'legacy' => 1, 'respond' => 11, 'tool' => 12], 'records' => 25]];
    }

    private static function packed(array $value): array
    {
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::packed($child);
            }
        }
        if (array_key_exists('status', $value) && is_array($value['body'] ?? null)) {
            $value['body'] = json_encode($value['body'], JSON_THROW_ON_ERROR);
        }

        return $value;
    }
}
