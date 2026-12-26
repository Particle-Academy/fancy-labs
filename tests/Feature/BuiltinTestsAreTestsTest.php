<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\DocTools;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The tests flabs ships with are tests: rows, approved, digested, with lanes.
 *
 * ## Why this exists
 *
 * They used to be hardcoded `Scenario` and `DocScenario` objects that ran with
 * no gate, no digest and no lanes, down a path no other test used -- so "a
 * test" meant two different instruments depending on who wrote it. A migration
 * turned them into `lab_tests` rows. This pins that they arrived as tests like
 * any other, and that the digest the MIGRATION computed is the digest
 * `TestSpec` computes -- if those ever disagree, every built-in refuses to run
 * as "edited outside the gate".
 */
final class BuiltinTestsAreTestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_builtin_is_an_approved_test_whose_digest_verifies(): void
    {
        $builtins = DB::table('lab_tests')->where('author', 'builtin')->get()->map(LabTests::shape(...))->all();

        // 7 + 12 + 12 + 17 + 1 = 49 until 2026-11-12, then +2: the sidecar-auth
        // tests (sidecar-auth-python-v1, sidecar-auth-node-v1), authored as
        // 'builtin' through LabTests' audited path by migration
        // 2026_11_13_000600_add_sidecar_auth_tests (commit b6aadbe). The audited
        // amendments (2026_11_12_000200 Map removal, 2026_11_13_000700 unsupplied
        // images) add no row on a fresh database: it is seeded with the current
        // words, so they amend nothing. The 12 image versions are not 'builtin'.
        // Then +2 on 2026-11-13: the passkeys tests (passkeys-laravel-v1,
        // passkeys-node-v1), by migration 2026_11_13_001000_add_passkeys_tests.
        // Then +1 on 2026-11-13: every-component-kit-v1, an eighteenth whole-kit
        // site test, by migration 2026_11_13_001100_add_every_component_kit_brief.
        // Then +1 on 2026-11-14: cowork-laravel-v1 (CC-fancy-0037), by migration
        // 2026_11_14_000100_add_cowork_tests, and +1 the same day: cowork-laravel-v2
        // (Genie's WebSockets service; v1 is frozen certificate evidence), by
        // migration 2026_11_14_000200_add_cowork_v2_test.
        $this->assertCount(56, $builtins, 'Seven flow tests, twelve documents tests, twelve one-page sites tests, eighteen whole-kit site tests, one copilot test, two sidecar-auth tests, two passkeys tests and two cowork tests ship with flabs (builtin_tests.php + doc_briefs.php + site_briefs.php + site_kit_briefs.php + copilot_briefs.php + sidecar_briefs.php + passkeys_briefs.php + cowork_briefs.php).');
        $this->assertSame(['sidecar-auth-node-v1', 'sidecar-auth-python-v1'], collect($builtins)->where('kind', 'sidecar')->pluck('slug')->sort()->values()->all());
        $this->assertSame(['passkeys-laravel-v1', 'passkeys-node-v1'], collect($builtins)->where('kind', 'passkeys')->pluck('slug')->sort()->values()->all());
        $this->assertSame(['cowork-laravel-v1', 'cowork-laravel-v2'], collect($builtins)->where('kind', 'cowork')->pluck('slug')->sort()->values()->all());

        foreach ($builtins as $test) {
            $this->assertSame(LabTests::STATUS_APPROVED, $test['status'], "{$test['slug']} is not approved.");
            $this->assertNotNull($test['slug']);
            $this->assertTrue(
                hash_equals($test['digest'], LabTests::specOf($test)->digest()),
                "{$test['slug']}: the migration's digest is not TestSpec's, so it would refuse to run as edited outside the gate.",
            );
            $this->assertNotEmpty((new TestLanes)->forTest($test['id']), "{$test['slug']} has no lane to run.");
            $this->assertNotSame('', trim($test['brief']), "{$test['slug']} has no brief");
            $this->assertNotSame('', trim($test['structural']), "{$test['slug']} has no structural expectation");
            $this->assertNotSame('', trim($test['semantic']), "{$test['slug']} has no semantic expectation");
        }
    }

    public function test_every_builtin_flow_test_carries_its_input_and_a_reference_graph_that_imports(): void
    {
        foreach ((new LabTests)->approved(TestSpec::LAB_FLOW) as $test) {
            if ($test['author'] !== 'builtin') {
                continue;
            }

            // A flow run with no input starves the graph and the verdict blames
            // the agent -- the reason input is part of the spec. The one honest
            // exception is a test whose graph loads its own fixture.
            if (! in_array('lab_fixture', $test['must_use_kinds'], true)) {
                $this->assertNotSame([], $test['input'], "{$test['slug']} starts with no input and loads no fixture.");
            }
            $this->assertNotNull($test['reference_graph'], "{$test['slug']} has no control.");

            $import = Workflow::import($test['reference_graph'], registry: app(NodeKindRegistry::class));
            $this->assertTrue($import->ok, "{$test['slug']}'s reference graph does not import.");
        }
    }

    /**
     * The ratchet. A writer added upstream with no approved test would otherwise
     * show up as a quietly smaller denominator rather than as a red test.
     */
    public function test_every_document_writer_has_an_approved_test(): void
    {
        $kinds = array_values(array_unique(array_column((new LabTests)->approved(TestSpec::LAB_DOCUMENTS), 'kind')));

        $this->assertEqualsCanonicalizing(DocTools::KINDS, $kinds);
    }

    /**
     * A documents test pointing at an undeclared mode fails at run time, in the
     * expensive place, after the model has already been called.
     */
    public function test_every_documents_test_names_a_mode_that_exists(): void
    {
        $modes = array_keys(config('prism-harness.agent.modes', []));

        foreach ((new LabTests)->forLab(TestSpec::LAB_DOCUMENTS) as $test) {
            $this->assertContains(LabTest::fromRow($test)->mode(), $modes, "Test #{$test['id']} names an undeclared mode");
        }
    }
}
