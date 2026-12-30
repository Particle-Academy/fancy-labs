<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\TeachersAidChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TeachersAidReceiptFixture;
use Tests\TestCase;

/** Hand-written contract observations, never native candidate evidence. */
final class TeachersAidChecksTest extends TestCase
{
    public function test_the_complete_consumer_contract_passes_every_check(): void
    {
        $result = TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed(TeachersAidReceiptFixture::good()));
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
        $run = TeachersAidReceiptFixture::good();
        $at = &$run;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertContains($check, array_column(TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures'], 'check'));
    }

    public function test_missing_capture_or_nonzero_drivers_cannot_pass(): void
    {
        $this->assertNotEmpty(TeachersAidChecks::evaluate([])['failures']);
        $run = TeachersAidReceiptFixture::good();
        $run['driver_exits']['live'] = 7;
        $this->assertContains('capture', array_column(TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures'], 'check'));
        $run = TeachersAidReceiptFixture::good();
        $run['errors'] = ['A driver failed after plausible output.'];
        $this->assertContains('capture', array_column(TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures'], 'check'));
    }

    public static function unfinishedSqlCases(): array
    {
        return array_combine(array_keys(TeachersAidChecks::BAD_ENDINGS), array_map(static fn (string $id): array => [$id], array_keys(TeachersAidChecks::BAD_ENDINGS)));
    }

    public static function drivers(): array
    {
        return ['live' => ['live'], 'in-process' => ['inproc']];
    }

    #[DataProvider('drivers')]
    public function test_a_nonzero_driver_fails_an_otherwise_complete_capture(string $driver): void
    {
        $run = TeachersAidReceiptFixture::good();
        $this->assertSame([], TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures']);
        $run['driver_exits'][$driver] = 1;
        $failures = TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures'];
        $this->assertCount(1, $failures);
        $this->assertSame('capture', $failures[0]['check']);
    }

    #[DataProvider('unfinishedSqlCases')]
    public function test_each_unfinished_case_must_have_no_saved_sql_reply(string $id): void
    {
        $run = TeachersAidReceiptFixture::good();
        $this->assertSame([], TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures']);
        $run['sqlite']['cases']['bad-'.$id] = 1;
        $failures = TeachersAidChecks::evaluate(TeachersAidReceiptFixture::packed($run))['failures'];
        $this->assertCount(1, $failures);
        $this->assertSame('unfinished-endings', $failures[0]['check']);
        $this->assertStringContainsString($id.' SQL', $failures[0]['detail']);
    }
}
