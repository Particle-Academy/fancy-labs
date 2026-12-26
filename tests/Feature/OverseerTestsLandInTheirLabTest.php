<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Overseer\OverseerTools;
use App\Lab\Tests\FlowKinds;
use App\Lab\Tests\LabTests;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Tools\ToolRegistry;
use Tests\TestCase;

/**
 * What the Overseer drafts is a test like any other, in the lab that runs it.
 *
 * ## The defect this pins
 *
 * The Overseer wrote its drafts to a table and a page of its own. A person asked
 * it for a documents test, it said it had drafted one, and the Documents lab
 * showed nothing -- because the Documents lab never read that table. Later the
 * labs listed its drafts BESIDE hardcoded briefs that were a different kind of
 * thing. There is now one kind of test, and a lab page lists all of them.
 *
 * Checked through the PAGE PROPS rather than the store: a store that holds the
 * row while the page never reads it is exactly the shape of the original bug.
 */
final class OverseerTestsLandInTheirLabTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_drafted_documents_test_is_listed_on_the_documents_lab_with_its_lane(): void
    {
        $answer = (string) $this->tool('draft_document_test')->handle(
            title: 'A board pack workbook',
            kind: 'workbook',
            brief: 'Build a one-sheet revenue review.',
            structural: 'A readable xlsx with a styled header row.',
            semantic: 'Money reads as money.',
            reference_ids: '',
        );

        $this->assertStringContainsString('Drafted test #', $answer);
        $this->assertStringContainsString('/tests/', $answer);
        $this->assertStringContainsString('Its lanes: php · ', $answer, 'A draft is told which lane it starts with.');

        $this->get('/docs')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Lab')
                ->where('lab', 'documents')
                ->where('tests', fn ($tests): bool => collect($tests)->contains(
                    fn ($t): bool => $t['title'] === 'A board pack workbook'
                        && $t['status'] === LabTests::STATUS_DRAFT
                        && $t['author'] === 'overseer'
                        && count($t['lanes']) === 1,
                ))
                // The built-ins are on the same list, as the same kind of row.
                ->where('tests', fn ($tests): bool => collect($tests)->contains(
                    fn ($t): bool => $t['slug'] === 'quarterly-revenue-workbook' && $t['author'] === 'builtin',
                )));
    }

    public function test_a_drafted_flow_test_is_listed_on_the_flow_lab_with_its_input(): void
    {
        $kind = FlowKinds::bare()[0];

        $answer = (string) $this->tool('draft_flow_test')->handle(
            title: 'Retry then notify',
            brief: 'Retry a failing call three times, then tell someone. Payload: {"url": string}.',
            structural: 'A trigger, a retry step and a notification.',
            semantic: 'A person is told only after the retries are exhausted.',
            input_json: '{"url": "https://example.test/flaky"}',
            must_use_kinds: $kind,
            expects_pause: false,
        );

        $this->assertStringContainsString('Flow lab', $answer);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Lab')
                ->where('lab', 'flow')
                ->where('tests', fn ($tests): bool => collect($tests)->contains(
                    fn ($t): bool => $t['title'] === 'Retry then notify'
                        && $t['status'] === LabTests::STATUS_DRAFT
                        && $t['mustUseKinds'] === [$kind]
                        && $t['input'] === ['url' => 'https://example.test/flaky'],
                )));
    }

    public function test_a_flow_test_naming_an_unknown_kind_or_bad_input_is_rejected_and_not_written(): void
    {
        $before = DB::table('lab_tests')->count();

        $kinds = (string) $this->tool('draft_flow_test')->handle(
            title: 'Bad kinds',
            brief: 'b',
            structural: 's',
            semantic: 'm',
            input_json: '{}',
            must_use_kinds: 'no_such_kind_anywhere',
            expects_pause: false,
        );

        $this->assertStringStartsWith('Rejected', $kinds);
        $this->assertStringContainsString('no_such_kind_anywhere', $kinds);

        $input = (string) $this->tool('draft_flow_test')->handle(
            title: 'Bad input',
            brief: 'b',
            structural: 's',
            semantic: 'm',
            input_json: 'not json',
        );

        $this->assertStringStartsWith('Rejected', $input);
        $this->assertSame($before, DB::table('lab_tests')->count());
    }

    /**
     * The Overseer holds no step of the gate, and cannot build what is judged.
     *
     * A closed list rather than a search for "approve": a tool named
     * `mark_ready` that approves would pass a name search and defeat the gate.
     */
    public function test_the_overseer_has_exactly_these_tools_and_none_of_them_runs_the_gate(): void
    {
        $names = array_map(static fn ($tool): string => $tool->name(), (new OverseerTools)->all());
        sort($names);

        $expected = [
            'draft_document_test',
            'draft_flow_test',
            'list_flow_kinds',
            'list_references',
            'list_tests',
            'list_writers',
            'propose_finding',
            'revise_document_test',
            'revise_flow_test',
            'run_history',
            'set_test_lanes',
        ];

        $this->assertSame($expected, $names);

        // The mode NAMES exactly these and the harness's recall, never '*'.
        $configured = app(ModeRegistry::class)->resolve('overseer')->tools;
        sort($configured);
        $this->assertSame(self::withRecall($expected), $configured, "The overseer mode's tool list and OverseerTools::all() disagree.");
    }

    /**
     * What the harness actually hands the Overseer on a turn.
     *
     * The mode once named '*', which the harness resolves to every registered
     * factory -- including the document writers. The Overseer held
     * write_workbook and could build the artifact under judgement, and the list
     * of its tools said nothing about it.
     */
    public function test_an_overseer_turn_resolves_no_writer(): void
    {
        $user = User::query()->create(['name' => 'Overseer', 'email' => 'overseer@flabs.local', 'password' => 'x']);
        $session = PrismHarness::session($user, 'overseer-tools-test');
        $session->usingMode('overseer');

        $resolved = array_keys(app(ToolRegistry::class)->resolve(app(ModeRegistry::class)->resolve('overseer')->tools, $session));
        sort($resolved);

        $this->assertSame(self::withRecall(array_map(static fn ($tool): string => $tool->name(), (new OverseerTools)->all())), $resolved);

        foreach ($resolved as $name) {
            $this->assertStringStartsNotWith('write_', $name);
            $this->assertStringStartsNotWith('describe_', $name);
        }
    }

    public function test_the_old_overseer_page_is_gone_and_redirects_to_a_lab(): void
    {
        $this->get('/overseer')->assertRedirect('/docs');
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function withRecall(array $names): array
    {
        $names[] = 'recall_context';
        sort($names);

        return $names;
    }

    private function tool(string $name): object
    {
        foreach ((new OverseerTools)->all() as $tool) {
            if ($tool->name() === $name) {
                return $tool;
            }
        }

        $this->fail("The Overseer has no tool named {$name}.");
    }
}
