<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

/**
 * The engine a Flow lane's exported graph runs on.
 *
 * The agent builds with the same authoring tools on every lane, and the lab's
 * structural check reads the same exported WorkflowSchema. What a runtime
 * changes is the ENGINE that executes it: fancy-flow-php in-process, or the
 * Node, Python or Rust engine through a lane runner — each with the lab's own
 * five kinds ported beside it and the same hermetic box around it.
 */
interface FlowRuntime
{
    /** The runtime's name, as a lane names it. */
    public function name(): string;

    /**
     * Run a WorkflowSchema once.
     *
     * `unsupported` names the graph's kinds this engine has NO EXECUTOR for.
     * When it is not empty nothing ran, and the answer is about the engine, not
     * the graph: the Node engine leaves `api_request`, `wait`, `llm_call` and a
     * dozen more to its host, and the Python engine ships no `agent`.
     *
     * `snapshots` is what the graph's `lab_snapshot` nodes recorded, which the
     * node carries on the event stream rather than in `outputs`; its shape and
     * bounds are {@see SnapshotEvidence}'s, the same on every engine.
     *
     * @param  array<string,mixed>  $schema
     * @param  array<string, array<string,mixed>>  $initialInputs  payload per entry node id
     * @return array{ok:bool, errors:list<string>, warnings:list<string>, paused:bool, paused_detail:mixed, outputs:array<string,mixed>, unsupported:list<string>, snapshots:list<array<string,mixed>>, snapshots_omitted:int}
     */
    public function run(array $schema, array $initialInputs): array;

    /**
     * Every kind id this engine can execute, the lab's own included; null when
     * it executes every kind the lab registers.
     *
     * @return list<string>|null
     */
    public function executableKinds(): ?array;

    /**
     * The engine package this runtime executes with.
     *
     * @return array{name:string, version:?string}
     */
    public function package(): array;
}
