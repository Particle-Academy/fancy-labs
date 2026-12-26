<?php

declare(strict_types=1);

namespace App\Lab;

use FancyFlow\Mcp\Store\DraftStore;
use Illuminate\Support\Facades\Cache;

/**
 * An append-only log of one run, written AS IT HAPPENS so a person can watch.
 *
 * ## Why a log and not a websocket
 *
 * The run and the watcher are separate HTTP requests. The run appends here as
 * each step completes; the page polls for entries after the last sequence it
 * saw. That needs no broker, no daemon and no second protocol, and it survives
 * a reload — a viewer who refreshes mid-run rejoins where they left off, which
 * a socket-only design loses.
 *
 * ## Graph snapshots are read from the MCP's OWN store
 *
 * After a mutating tool call the current draft is snapshotted straight out of
 * `DraftStore` — the same store `add_node` and `connect_nodes` wrote to. The
 * alternative was calling `export_workflow` on the agent's behalf between its
 * turns, which would put tool calls in its history that it never made and
 * change the thing being observed.
 *
 * **You watch the graph the agent is actually building, not a re-enactment.**
 */
final class RunLog
{
    private const TTL_SECONDS = 3600;

    /**
     * Called with every entry as it is appended, when set.
     *
     * A lane mirrors its log into `lab_lane_activities` this way. The log lives
     * in the cache for an hour, which suits watching a run; a lane's steps must
     * outlive the watching, and the runners already narrate every step through
     * this one method — so the lane hears the same narration rather than a
     * second account of the run that could disagree with it.
     *
     * @var (\Closure(string, array<string,mixed>): void)|null
     */
    private ?\Closure $mirror = null;

    public function __construct(public readonly string $runId) {}

    /** @param \Closure(string, array<string,mixed>): void $mirror */
    public function mirrorTo(\Closure $mirror): self
    {
        $this->mirror = $mirror;

        return $this;
    }

    public static function start(string $name): self
    {
        // Name + counter + RANDOM SUFFIX.
        //
        // The counter alone was not unique. It lives in the cache, so
        // `cache:clear` (or a TTL expiry, or a different cache store) resets it
        // to zero and the next run reuses `lane-7-0` -- appending to a
        // previous run's log, and showing a viewer a build that already
        // happened. Caught in testing when a "fresh" run came back with 70
        // entries and a verdict before the agent had made a call.
        //
        // A collision here is worse than an ugly id: the page cannot tell a
        // stale log from a live one, so it reports someone else's run as this
        // one's.
        $seq = (int) Cache::increment('flabs:run-seq');
        $log = new self($name.'-'.$seq.'-'.bin2hex(random_bytes(3)));

        Cache::put($log->key('meta'), [
            'runId' => $log->runId,
            'name' => $name,
            'startedAt' => (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM),
            'state' => 'running',
        ], self::TTL_SECONDS);

        Cache::put($log->key('entries'), [], self::TTL_SECONDS);

        return $log;
    }

    /**
     * Append one entry.
     *
     * @param  array<string,mixed>  $entry
     */
    public function append(string $type, array $entry = []): void
    {
        $entries = $this->entries();

        $entries[] = $entry + [
            'seq' => count($entries) + 1,
            'type' => $type,
            'at' => (new \DateTimeImmutable)->format('H:i:s'),
        ];

        Cache::put($this->key('entries'), $entries, self::TTL_SECONDS);

        if ($this->mirror !== null) {
            ($this->mirror)($type, $entry);
        }
    }

    /**
     * Snapshot the draft the agent is building, from the MCP's own store.
     *
     * Silent when there is no draft yet — the agent lists and describes kinds
     * before it creates anything, and an error there would be noise about a
     * perfectly ordinary phase of the work.
     */
    public function snapshotGraph(?string $workflowId): void
    {
        if ($workflowId === null) {
            return;
        }

        $draft = app(DraftStore::class)->get($workflowId);

        if ($draft === null) {
            return;
        }

        // `DraftWorkflow::toArray()` is FLAT (`{id, metadata, nodes, edges}`),
        // while WorkflowSchema v1 nests under `graph`. Shaped here so the page
        // renders the same document the exporter would produce -- a viewer
        // watching a shape the runtime never sees would be watching a
        // re-enactment.
        $draftArray = $draft->toArray();

        $this->append('graph', [
            'workflowId' => $workflowId,
            'schema' => [
                'version' => 1,
                'metadata' => $draftArray['metadata'] ?? [],
                'graph' => [
                    'nodes' => $draftArray['nodes'] ?? [],
                    'edges' => $draftArray['edges'] ?? [],
                ],
            ],
            'nodeCount' => count($draftArray['nodes'] ?? []),
            'edgeCount' => count($draftArray['edges'] ?? []),
        ]);
    }

    public function finish(string $state, array $summary = []): void
    {
        $meta = $this->meta();
        $meta['state'] = $state;
        $meta['finishedAt'] = (new \DateTimeImmutable)->format(\DateTimeInterface::ATOM);
        $meta['summary'] = $summary;

        Cache::put($this->key('meta'), $meta, self::TTL_SECONDS);
    }

    /** @return list<array<string,mixed>> */
    public function entries(int $after = 0): array
    {
        $all = Cache::get($this->key('entries'), []);

        if ($after <= 0) {
            return $all;
        }

        return array_values(array_filter($all, static fn (array $e): bool => ($e['seq'] ?? 0) > $after));
    }

    /** @return array<string,mixed> */
    public function meta(): array
    {
        return Cache::get($this->key('meta'), ['runId' => $this->runId, 'state' => 'unknown']);
    }

    private function key(string $suffix): string
    {
        return 'flabs:run:'.$this->runId.':'.$suffix;
    }
}
