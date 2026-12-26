<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Flow\LabNodes;
use FancyFlow\Engine\FlowRunner;
use FancyFlow\ExecutorRegistry;
use FancyFlow\Mcp\Support\FlowAuthoring;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Schema\FlowEdge;
use FancyFlow\Schema\FlowGraph;
use FancyFlow\Schema\FlowNode;
use Tests\TestCase;

/**
 * The lab's own kinds must be BOTH runnable and AUTHORABLE.
 *
 * These are separate wirings and either can be present without the other. A
 * kind with no executor authors cleanly and fails at run time; an executor with
 * no registered kind runs but is invisible to the agent and routes through a
 * single `out`. A consumer shipped the second shape for months and it presented
 * to them as "my templates render empty".
 *
 * This file is a WIRING assertion, not a data one — the distinction a consumer report drew,
 * and the reason the whole class was invisible to conformance. Every fixture row
 * we have describes what a kind DECLARES; none asks whether the code reading the
 * declaration can see it. That is what is asserted here.
 *
 * Written in PHPUnit rather than Pest: the starter kit ships PHPUnit, and a new
 * test dependency needs the owner's approval. The substance is unaffected.
 */
final class LabNodesAreAuthorableTest extends TestCase
{
    private function authoring(): FlowAuthoring
    {
        return FlowAuthoring::withHostKinds(app(NodeKindRegistry::class));
    }

    public function test_all_five_lab_kinds_are_in_the_container_registry(): void
    {
        // The container's singleton specifically -- the same one FlowRunner
        // resolves and the MCP copies from. A private registry of our own would
        // pass a weaker version of this test and prove nothing.
        $kinds = app(NodeKindRegistry::class);

        foreach (['lab_fixture', 'lab_assert', 'lab_score', 'lab_snapshot', 'lab_gate'] as $name) {
            $this->assertNotNull($kinds->get($name), "lab kind {$name} is not registered");
        }
    }

    public function test_registering_lab_kinds_adds_to_the_builtins_rather_than_replacing_them(): void
    {
        $kinds = app(NodeKindRegistry::class);

        // Representative builtins across categories, not a magic total. The
        // risk being guarded is "registering host kinds REPLACED the builtins";
        // a total count does not test that any better and breaks the moment a
        // builtin is added -- as it did on the first run here, because the
        // Laravel layer contributes `agent` on top of the framework-free 26.
        foreach (['llm_call', 'branch', 'for_each', 'user_input', 'manual_trigger', 'agent'] as $builtin) {
            $this->assertNotNull($kinds->get($builtin), "builtin {$builtin} was lost");
        }

        $this->assertGreaterThanOrEqual(31, count($kinds->all()));
    }

    public function test_every_lab_kind_is_visible_through_the_mcp_authoring_catalogue(): void
    {
        // The half that was missing until fancy-flow-mcp 0.3.0. An agent that
        // cannot SEE a kind cannot author with it, however well it runs.
        $authoring = $this->authoring();

        foreach (LabNodes::kinds() as $kind) {
            $this->assertNotNull(
                $authoring->kinds()->get($kind->name),
                "{$kind->name} is not authorable through the MCP",
            );
        }
    }

    public function test_lab_assert_is_described_with_its_real_ports(): void
    {
        // `lab_assert` publishes pass/fail and no `out`. If the catalogue
        // reported `out`, an agent would author an edge that delivers nothing --
        // silently, which is the failure this node exists to keep under load.
        $described = $this->authoring()->describeKind($this->authoring()->kinds()->get('lab_assert'));

        $this->assertSame(['pass', 'fail'], $described['ports']['outputs']);
    }

    public function test_lab_score_config_dependent_shape_is_resolved_not_reported_as_dynamic(): void
    {
        // The marker is useless to an authoring agent: "dynamic" says nothing
        // about whether {{ in.scores.tone }} will resolve. With a live registry
        // and a config the question is answerable, so it must be answered.
        $authoring = $this->authoring();
        $kind = $authoring->kinds()->get('lab_score');

        $one = $authoring->describeKind($kind, ['criteria' => ['accuracy']]);
        $two = $authoring->describeKind($kind, ['criteria' => ['accuracy', 'tone']]);

        $this->assertSame(
            ['total', 'criteria', 'scores.accuracy'],
            array_column($one['emits']['fields'], 'path'),
        );

        // And it MOVES with the config -- which is why `configDependent` has to
        // ride on the reply. An agent that cached the first answer is wrong
        // about the second.
        $this->assertSame(
            ['total', 'criteria', 'scores.accuracy', 'scores.tone'],
            array_column($two['emits']['fields'], 'path'),
        );

        $this->assertTrue($one['emits']['configDependent']);
    }

    public function test_lab_snapshot_declares_emitting_nothing_which_differs_from_not_declaring(): void
    {
        // `[]` and `null` are DIFFERENT answers. `[]` is grounds to refuse a
        // downstream reference; `null` means nobody has said, and refusing on
        // that basis rejects valid graphs.
        $described = $this->authoring()->describeKind($this->authoring()->kinds()->get('lab_snapshot'));

        $this->assertSame([], $described['emits']['fields']);
        $this->assertStringContainsString('emits no addressable fields', (string) $described['emits']['note']);
    }

    public function test_lab_gate_declares_that_it_pauses_without_running_the_graph(): void
    {
        // A host learns it needs a resume path before its first run parks
        // itself forever.
        $this->assertSame('approval', app(NodeKindRegistry::class)->get('lab_gate')->pausesForHuman);
    }

    public function test_a_lab_assert_routes_through_its_named_port_to_a_real_downstream_node(): void
    {
        // The end-to-end wiring assertion, and the one that would have caught
        // the engine bug: kind declares pass/fail, executor returns a branch,
        // and the edge leaving `pass` must actually DELIVER.
        $graph = new FlowGraph(
            [
                new FlowNode('f', 'lab_fixture', config: ['fixture' => 'customers']),
                new FlowNode('a', 'lab_assert', config: ['expression' => '{{ in.count }}', 'expectation' => 'rows loaded']),
                new FlowNode('s', 'lab_snapshot', config: ['label' => 'passed']),
            ],
            [
                new FlowEdge('e1', 'f', 'a'),
                new FlowEdge('e2', 'a', 's', sourceHandle: 'pass'),
            ],
        );

        $result = (new FlowRunner)->run($graph, app(ExecutorRegistry::class));

        $this->assertTrue($result->ok);

        // A NODE'S OUTPUT IS NOT ITS PORT VALUE when the Port:: sugar is used.
        // `output()` is the raw executor return -- here the `Port::branch`
        // wrapper -- while the unwrapped `value` is what travels the edge. Worth
        // pinning: an agent reading `output()` and expecting the payload gets
        // `{branch, value}`, two fields no kind declares.
        $raw = $result->output('a');
        $this->assertSame('pass', $raw['branch']);
        $this->assertTrue($raw['value']['passed']);

        $ran = [];
        foreach ($result->events as $event) {
            if ($event->type === 'node-status' && $event->status === 'running') {
                $ran[] = $event->nodeId;
            }
        }

        // `s` ran, which is only true if the `pass` edge delivered.
        $this->assertContains('s', $ran);
    }

    public function test_a_correctly_wired_lab_graph_emits_no_undelivered_edge_warnings(): void
    {
        // The engine warns when an edge names a port nothing publishes. On a
        // graph the lab itself authored that must be silent -- otherwise the lab
        // is teaching a shape it also flags.
        $graph = new FlowGraph(
            [
                new FlowNode('f', 'lab_fixture'),
                new FlowNode('a', 'lab_assert', config: ['expression' => '{{ in.count }}']),
                new FlowNode('s', 'lab_snapshot', config: ['label' => 'ok']),
            ],
            [new FlowEdge('e1', 'f', 'a'), new FlowEdge('e2', 'a', 's', sourceHandle: 'pass')],
        );

        $result = (new FlowRunner)->run($graph, app(ExecutorRegistry::class));

        $warnings = [];
        foreach ($result->events as $event) {
            if ($event->type === 'log' && $event->level === 'warn') {
                $warnings[] = $event->message;
            }
        }

        $this->assertSame([], $warnings);
    }

    public function test_a_broken_assertion_is_reported_differently_from_a_failed_one(): void
    {
        // A typo'd path is not a failing expectation. Reporting "assertion
        // failed" for a path that names nothing sends a reader to debug data
        // that was never the problem -- the same collapse as `''` for an
        // unresolvable path, one level up in the reporting.
        $graph = new FlowGraph(
            [
                new FlowNode('f', 'lab_fixture'),
                new FlowNode('a', 'lab_assert', config: ['expression' => '{{ in.nonsense }}']),
            ],
            [new FlowEdge('e1', 'f', 'a')],
        );

        $out = (new FlowRunner)->run($graph, app(ExecutorRegistry::class))->output('a')['value'];

        $this->assertTrue($out['broken']);
        $this->assertStringContainsString('did not resolve', $out['reason']);
    }
}
