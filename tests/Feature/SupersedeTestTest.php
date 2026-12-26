<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * `supersedeBy()`: retire an approved test in favour of ANOTHER test that is
 * already approved, when `amend()` (which writes a new draft revision) does not
 * fit -- the successor exists and holds the passing runs. First use: the Reverb
 * co-work test (cowork-laravel-v1) cannot run since Reverb was refused, and
 * cowork-laravel-v2 replaces it.
 *
 * The old test keeps its row, its runs and so the evidence its published
 * certificates cite; it stops gating certification; the change is audited in
 * lab_test_amendments exactly as an amendment is. CLI and UI share the model.
 */
final class SupersedeTestTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_approved_test_is_superseded_by_another_approved_one_and_audited(): void
    {
        $tests = new LabTests;
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');
        $this->run_on($old['id']);
        (new Benchmarks)->save('cowork', 'Co-work', [$old['id'], $new['id']], ['fancy-cowork-php']);

        $result = $tests->supersedeBy($old['id'], $new['id'], 'Reverb refused; v2 runs on Genie WebSockets.', 'cli:test');

        $this->assertSame('superseded', $result['from']['status']);
        $this->assertSame('approved', $result['to']['status']);
        $this->assertSame($old['id'], (int) $tests->find($new['id'])['supersedes_id']);
        // Kept, not deleted: the row and its runs are the evidence its certificates cite.
        $this->assertSame('superseded', $tests->find($old['id'])['status']);
        $this->assertSame(1, DB::table('lab_runs')->where('test_id', $old['id'])->count());
        // The successor's own slug and digest are untouched.
        $this->assertSame('cowork-v2', $tests->find($new['id'])['slug']);
        $this->assertSame($new['digest'], $tests->find($new['id'])['digest']);
        // The benchmark keeps exactly one copy of the successor.
        $this->assertSame([$new['id']], (new Benchmarks)->find('cowork')['tests']);

        $audit = DB::table('lab_test_amendments')->get();
        $this->assertCount(1, $audit);
        $this->assertSame($old['id'], (int) $audit[0]->from_test_id);
        $this->assertSame($new['id'], (int) $audit[0]->to_test_id);
        $this->assertSame('cowork-v1', $audit[0]->slug);
        $this->assertSame($old['digest'], $audit[0]->from_digest);
        $this->assertSame($new['digest'], $audit[0]->to_digest);
        $this->assertSame('cli:test', $audit[0]->actor);
        $this->assertSame('Reverb refused; v2 runs on Genie WebSockets.', $audit[0]->reason);
    }

    public function test_a_superseded_test_stops_gating_certification(): void
    {
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');
        (new Benchmarks)->save('cowork', 'Co-work', [$old['id'], $new['id']], ['fancy-cowork-php']);
        $gating = fn (): array => array_map(fn (array $item): int => (int) $item['test']['id'], (new LabCertification)->plan('fancy-cowork-php')['tests']);

        $this->assertSame([$old['id'], $new['id']], $gating());

        (new LabTests)->supersedeBy($old['id'], $new['id'], 'replaced', 'cli:test');

        $this->assertSame([$new['id']], $gating());
    }

    public function test_it_moves_a_benchmark_membership_the_successor_did_not_have(): void
    {
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');
        (new Benchmarks)->save('legacy', 'Legacy', [$old['id']]);

        (new LabTests)->supersedeBy($old['id'], $new['id'], 'replaced', 'cli:test');

        $this->assertSame([$new['id']], (new Benchmarks)->find('legacy')['tests']);
    }

    public function test_it_refuses_anything_but_two_distinct_approved_tests_in_one_lab_with_a_reason(): void
    {
        $tests = new LabTests;
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');
        $draft = $tests->draft($this->spec('Draft', 'sites'), 'builtin');
        $docs = $this->approved('Docs', 'docs-x', 'documents');

        $cases = [
            'needs a reason' => fn () => $tests->supersedeBy($old['id'], $new['id'], '   ', 'cli:test'),
            'not itself' => fn () => $tests->supersedeBy($old['id'], $old['id'], 'r', 'cli:test'),
            'successor approved' => fn () => $tests->supersedeBy($old['id'], $draft['id'], 'r', 'cli:test'),
            'retired test approved' => fn () => $tests->supersedeBy($draft['id'], $new['id'], 'r', 'cli:test'),
            'same lab' => fn () => $tests->supersedeBy($old['id'], $docs['id'], 'r', 'cli:test'),
            'unknown' => fn () => $tests->supersedeBy($old['id'], 999999, 'r', 'cli:test'),
        ];
        foreach ($cases as $name => $attempt) {
            try {
                $attempt();
                $this->fail("superseded although: {$name}");
            } catch (RuntimeException) {
                $this->assertSame('approved', $tests->find($old['id'])['status'], $name);
            }
        }
        $this->assertSame(0, DB::table('lab_test_amendments')->count());
    }

    public function test_a_successor_already_replacing_something_else_is_refused(): void
    {
        $tests = new LabTests;
        $a = $this->approved('A', 'a');
        $b = $this->approved('B', 'b');
        $c = $this->approved('C', 'c');
        $tests->supersedeBy($a['id'], $c['id'], 'first', 'cli:test');

        $this->expectException(RuntimeException::class);
        $tests->supersedeBy($b['id'], $c['id'], 'second', 'cli:test');
    }

    public function test_the_cli_supersedes_and_accepts_the_test_dash_id_form(): void
    {
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');

        $this->artisan('lab:supersede', ['id' => 'test-'.$old['id'], '--by' => (string) $new['id'], '--reason' => 'Reverb refused'])
            ->expectsOutputToContain("Test {$old['id']} is superseded by test {$new['id']}")
            ->assertSuccessful();

        $this->assertSame('superseded', (new LabTests)->find($old['id'])['status']);
        $this->assertStringStartsWith('cli', (string) DB::table('lab_test_amendments')->value('actor'));
    }

    public function test_the_cli_refuses_and_changes_nothing(): void
    {
        $old = $this->approved('Co-work v1', 'cowork-v1');

        $this->artisan('lab:supersede', ['id' => (string) $old['id'], '--by' => (string) $old['id'], '--reason' => 'x'])
            ->assertFailed();
        $this->artisan('lab:supersede', ['id' => (string) $old['id'], '--by' => '1'])
            ->assertFailed();

        $this->assertSame('approved', (new LabTests)->find($old['id'])['status']);
    }

    public function test_the_ui_action_is_the_same_operation_and_the_page_shows_it(): void
    {
        $old = $this->approved('Co-work v1', 'cowork-v1');
        $new = $this->approved('Co-work v2', 'cowork-v2');

        $this->postJson("/lab/tests/{$old['id']}/supersede", ['by' => $new['id'], 'reason' => ''])
            ->assertStatus(422);
        $this->postJson("/lab/tests/{$old['id']}/supersede", ['by' => $new['id'], 'reason' => 'Reverb refused'])
            ->assertOk()
            ->assertJsonPath('test.status', 'superseded');

        $this->assertStringStartsWith('ui', (string) DB::table('lab_test_amendments')->value('actor'));

        $this->get("/tests/{$old['id']}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('test.status', 'superseded')
                ->where('test.supersededBy.id', $new['id'])
                ->where('test.supersededBy.reason', 'Reverb refused'));
    }

    private function spec(string $title, string $lab = 'sites'): TestSpec
    {
        return $lab === 'documents'
            ? new TestSpec(lab: 'documents', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'xlsx')
            : new TestSpec(lab: 'sites', title: $title, brief: 'b '.$title, structural: 's', semantic: 'm', kind: 'site');
    }

    /** @return array<string,mixed> */
    private function approved(string $title, string $slug, string $lab = 'sites'): array
    {
        $tests = new LabTests;
        $test = $tests->draft($this->spec($title, $lab), 'builtin');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => $slug]);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $lab === 'documents' ? 'premium' : 'kit-v1']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    private function run_on(int $testId): void
    {
        DB::table('lab_runs')->insert([
            'test_id' => $testId, 'lab' => 'sites', 'digest' => (new LabTests)->find($testId)['digest'],
            'lane_order' => '[]', 'state' => 'done', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
