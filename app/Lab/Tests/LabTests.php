<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\KnownRed;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\RunDeletion;
use App\Lab\Lanes\TestLanes;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The labs' tests: the ONE place a test lives, whoever wrote it.
 *
 * ## Why there is no Overseer store
 *
 * The Overseer used to write drafts to a table and a page of its own, with
 * approve and launch there. Nothing it set up appeared in the lab that would run
 * it, so a person asked for a documents test and never saw one on the documents
 * page. Prism's lab, which this follows, has the Overseer insert into the same
 * table the lab lists and launches from. Two stores for one thing drift, and the
 * operator cannot find the test.
 *
 * ## The gate, and who can reach it
 *
 * draft → awaiting_approval → approved, then a launch. All three transitions are
 * a person's, on the test's own page, because that page shows the frozen spec
 * and the reference images exactly as they will execute. The Overseer has no
 * tool for any of them: an agent that can approve its own draft makes the gate
 * decorative.
 *
 * An approved test is frozen. A change is a revision: a new row, a new digest,
 * and the old row marked superseded, so every past verdict still points at the
 * words that produced it.
 */
final class LabTests
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_AWAITING = 'awaiting_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_SUPERSEDED = 'superseded';

    /**
     * The owner's ruling that lets an agent approve a ZERO-PAID test, by its
     * ForceTheQuestion id and the owner's answer (2026-11-15): "agents may approve
     * zero-paid tests". Every agent approval records it.
     */
    public const AGENT_APPROVAL_RULING = [
        'question' => 'q_0c6611d8-05aa-4edf-bc78-2790eb1f7e97',
        'text' => 'agents may approve zero-paid tests',
        'at' => '2026-11-15',
    ];

    /** Owner-approved advisor direction; approving its words never authorizes paid execution. */
    public const ADVISOR_APPROVAL_RULING = [
        'question' => 'showcase-advisor-owner-direction-2026-11-27',
        'text' => 'Lab tests are agent-approved; paid RUNS need the owner',
        'at' => '2026-11-27',
    ];

    /** The key a run, a scenario lookup and the history all address a test by. */
    public static function key(int $id): string
    {
        return 'test-'.$id;
    }

    /** The test id inside a key, or null when the string is not a key. */
    public static function idFromKey(string $key): ?int
    {
        return preg_match('/^test-(\d+)$/', $key, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Draft a test. It starts with one lane -- PHP, the lab's model -- because a
     * test with no lane is a test nobody can run; a person adds the rest.
     *
     * @param  array<string,mixed>|null  $referenceGraph  a known-good flow graph, the control a reference lane replays
     * @return array<string,mixed>
     */
    public function draft(TestSpec $spec, string $author, ?array $referenceGraph = null): array
    {
        $id = DB::table('lab_tests')->insertGetId($this->row($spec) + [
            'reference_graph' => $referenceGraph === null ? null : json_encode($referenceGraph),
            'status' => self::STATUS_DRAFT,
            'revision' => 1,
            'author' => $author,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new TestLanes)->ensureStarter($id);

        return $this->find($id);
    }

    /**
     * Change an APPROVED test's words: the one sanctioned way, audited.
     *
     * An approved test is frozen (revise() refuses it), because a run is judged
     * against the exact words it was approved with. When those words must change
     * anyway -- an owner ruling, a brief that asks for something that cannot
     * exist yet -- this writes a new DRAFT revision that supersedes it, moves the
     * slug to it, carries its lanes, benchmark membership and any known-red
     * mark, and records who, why and both digests in `lab_test_amendments`. The
     * new revision then goes through approval like any other.
     *
     * @return array<string,mixed>
     */
    public function amend(int $id, TestSpec $spec, string $reason): array
    {
        if (trim($reason) === '') {
            throw new RuntimeException('Amending an approved test needs a reason; it goes in the audit.');
        }

        $old = $this->find($id);
        if ($old['status'] !== self::STATUS_APPROVED) {
            throw new RuntimeException("Test #{$id} is {$old['status']}, not approved; amend() changes the current approved revision only.");
        }
        if ($old['lab'] !== $spec->lab) {
            throw new RuntimeException("Test #{$id} belongs to the {$old['lab']} lab; an amendment cannot move it.");
        }
        $errors = $spec->errors();
        if ($spec->lab !== TestSpec::LAB_FLOW && $errors !== []) {
            throw new RuntimeException('The amended test is not valid: '.implode(' ', $errors));
        }

        return DB::transaction(function () use ($id, $old, $spec, $reason): array {
            $newId = DB::table('lab_tests')->insertGetId($this->row($spec) + [
                'reference_graph' => $old['reference_graph'] === null ? null : json_encode($old['reference_graph']),
                'status' => self::STATUS_DRAFT,
                'revision' => ((int) $old['revision']) + 1,
                'supersedes_id' => $id,
                'author' => $old['author'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('lab_tests')->where('id', $id)->update(['status' => self::STATUS_SUPERSEDED, 'slug' => null, 'updated_at' => now()]);
            if ($old['slug'] !== null) {
                DB::table('lab_tests')->where('id', $newId)->update(['slug' => $old['slug']]);
            }

            (new TestLanes)->carryTo($id, $newId);
            (new TestLanes)->ensureStarter($newId);
            Benchmarks::carryTo($id, $newId);
            KnownRed::carryTo($id, $newId);

            $new = $this->find($newId);
            DB::table('lab_test_amendments')->insert([
                'from_test_id' => $id, 'to_test_id' => $newId, 'slug' => $old['slug'],
                'from_digest' => $old['digest'], 'to_digest' => $new['digest'],
                'actor' => KnownRed::actor(), 'reason' => $reason, 'created_at' => now(),
            ]);

            return $new;
        });
    }

    /**
     * Retire an approved test in favour of ANOTHER approved test that already
     * replaces it -- for when `amend()`, which writes a new draft revision, does
     * not fit because the successor exists and holds the passing runs. First use:
     * the Reverb co-work test, which cannot run since Reverb was refused
     * (q_63a8ab0c), superseded by its Genie WebSockets successor.
     *
     * The old test is KEPT: its row, runs and lanes stay, so every run a published
     * certificate cites stays readable. It only stops being approved, which is what
     * stops it gating certification. The successor gains `supersedes_id` (so its
     * page shows the history) and takes over the old test's benchmark memberships
     * it did not already have. Audited in lab_test_amendments like an amendment.
     *
     * @return array{from: array<string,mixed>, to: array<string,mixed>}
     */
    public function supersedeBy(int $id, int $byId, string $reason, string $actor): array
    {
        if (trim($reason) === '') {
            throw new RuntimeException('Superseding an approved test needs a reason; it goes in the audit.');
        }
        if ($id === $byId) {
            throw new RuntimeException("Test #{$id} cannot supersede itself.");
        }

        $old = $this->find($id);
        $new = $this->find($byId);
        if ($old['status'] !== self::STATUS_APPROVED) {
            throw new RuntimeException("Test #{$id} is {$old['status']}, not approved; only an approved test is superseded this way.");
        }
        if ($new['status'] !== self::STATUS_APPROVED) {
            throw new RuntimeException("Test #{$byId} is {$new['status']}; the successor must already be approved.");
        }
        if ($old['lab'] !== $new['lab']) {
            throw new RuntimeException("Test #{$id} belongs to the {$old['lab']} lab and #{$byId} to the {$new['lab']} lab; a successor stays in the same lab.");
        }
        if ($new['supersedes_id'] !== null) {
            throw new RuntimeException("Test #{$byId} already supersedes test #{$new['supersedes_id']}.");
        }

        return DB::transaction(function () use ($id, $byId, $old, $new, $reason, $actor): array {
            DB::table('lab_tests')->where('id', $id)->update(['status' => self::STATUS_SUPERSEDED, 'slug' => null, 'updated_at' => now()]);
            DB::table('lab_tests')->where('id', $byId)->update(['supersedes_id' => $id, 'updated_at' => now()]);

            // Memberships: the successor keeps one copy; any the old test held alone move over.
            foreach (DB::table('lab_benchmark_tests')->where('test_id', $id)->get() as $membership) {
                $alreadyThere = DB::table('lab_benchmark_tests')
                    ->where('benchmark_id', $membership->benchmark_id)->where('test_id', $byId)->exists();
                $row = DB::table('lab_benchmark_tests')->where('benchmark_id', $membership->benchmark_id)->where('test_id', $id);
                $alreadyThere ? $row->delete() : $row->update(['test_id' => $byId, 'updated_at' => now()]);
            }

            DB::table('lab_test_amendments')->insert([
                'from_test_id' => $id, 'to_test_id' => $byId, 'slug' => $old['slug'],
                'from_digest' => $old['digest'], 'to_digest' => $new['digest'],
                'actor' => $actor, 'reason' => $reason, 'created_at' => now(),
            ]);

            return ['from' => $this->find($id), 'to' => $this->find($byId)];
        });
    }

    /**
     * The audited supersession that retired this test, if one did.
     *
     * @return array{id: int, title: string, reason: string, actor: string, at: string}|null
     */
    public function supersededBy(int $id): ?array
    {
        $audit = DB::table('lab_test_amendments')->where('from_test_id', $id)->orderByDesc('id')->first();
        if ($audit === null) {
            return null;
        }
        $to = DB::table('lab_tests')->find($audit->to_test_id);

        return [
            'id' => (int) $audit->to_test_id,
            'title' => (string) ($to->title ?? ''),
            'reason' => (string) $audit->reason,
            'actor' => (string) $audit->actor,
            'at' => (string) $audit->created_at,
        ];
    }

    /**
     * @param  array<string,mixed>|null  $referenceGraph  null keeps the previous revision's
     * @return array<string,mixed>
     */
    public function revise(int $id, TestSpec $spec, ?array $referenceGraph = null): array
    {
        $old = $this->find($id);

        if ($old['status'] === self::STATUS_APPROVED) {
            throw new RuntimeException('An approved test is frozen and cannot be revised; draft a new one.');
        }

        if ($old['status'] === self::STATUS_SUPERSEDED) {
            throw new RuntimeException("Test #{$id} is already superseded; revise its latest revision instead.");
        }

        if ($old['lab'] !== $spec->lab) {
            throw new RuntimeException("Test #{$id} belongs to the {$old['lab']} lab; a revision cannot move it.");
        }

        $graph = $referenceGraph ?? $old['reference_graph'];

        $newId = DB::table('lab_tests')->insertGetId($this->row($spec) + [
            'reference_graph' => $graph === null ? null : json_encode($graph),
            'status' => self::STATUS_DRAFT,
            'revision' => ((int) $old['revision']) + 1,
            'supersedes_id' => $id,
            'author' => $old['author'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('lab_tests')->where('id', $id)->update([
            'status' => self::STATUS_SUPERSEDED,
            'updated_at' => now(),
        ]);

        (new TestLanes)->carryTo($id, $newId);
        (new TestLanes)->ensureStarter($newId);
        Benchmarks::carryTo($id, $newId);
        KnownRed::carryTo($id, $newId);

        return $this->find($newId);
    }

    /** @return array<string,mixed> */
    public function requestApproval(int $id): array
    {
        return $this->transition($id, self::STATUS_DRAFT, self::STATUS_AWAITING, [
            'approval_requested_at' => now(),
        ]);
    }

    /**
     * Whether no lane of this test can make a paid call: it has lanes, and every
     * one is a scripted reference from LaneCatalog::ZERO_PAID_REFERENCES. A test
     * with no lanes is NOT zero-paid: a run would give it the model starter lane.
     */
    public function isZeroPaid(int $id): bool
    {
        $lanes = DB::table('lab_test_lanes')->where('test_id', $id)->get();
        if ($lanes->isEmpty()) {
            return false;
        }
        foreach ($lanes as $lane) {
            if ($lane->builder === 'model' || ! in_array($lane->reference, LaneCatalog::ZERO_PAID_REFERENCES, true)) {
                return false;
            }
            if ($lane->reference === FlowUxReference::NAME && ! FlowUxReference::matches($this->find($id), (array) $lane)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An agent approves zero-paid tests and the specifically authorized advisor
     * brief. The advisor exception never authorizes a paid run.
     * Records the agent and the ruling on the test and in lab_test_approvals.
     *
     * @return array<string,mixed>
     */
    public function approveAsAgent(int $id, string $agent, string $note = ''): array
    {
        $agent = trim($agent);
        if ($agent === '') {
            throw new RuntimeException('An agent approval names the agent; it goes in the audit.');
        }
        $test = $this->find($id);
        $authority = $this->agentApprovalAuthority($id);
        if ($authority === null) {
            throw new RuntimeException("Test #{$id} has a lane that can make a paid call (or no lanes yet), so only a person can approve it.");
        }
        $ruling = json_encode($authority, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($id, $agent, $note, $test, $ruling): array {
            $approved = $this->transition($id, self::STATUS_AWAITING, self::STATUS_APPROVED, [
                'approved_at' => now(),
                'approved_by_agent' => $agent,
                'approval_ruling' => $ruling,
            ]);
            $this->auditApproval($id, 'agent:'.$agent, 'approved', (string) $test['digest'], $ruling, $note);

            return $approved;
        });
    }

    /**
     * A lane change left the recorded agent approval's scope, so the test goes
     * back to awaiting a person. A person's approval
     * is left alone. Called by TestLanes after every lane change.
     */
    public function returnIfNoLongerZeroPaid(int $id, string $actor = 'lanes'): void
    {
        $test = $this->find($id);
        if ($test['status'] !== self::STATUS_APPROVED || $test['approved_by_agent'] === null || $this->agentApprovalAuthority($id) !== null) {
            return;
        }
        DB::table('lab_tests')->where('id', $id)->update([
            'status' => self::STATUS_AWAITING, 'approved_at' => null, 'approved_by_agent' => null,
            'approval_ruling' => null, 'updated_at' => now(),
        ]);
        $this->auditApproval($id, $actor, 'returned', (string) $test['digest'], null, 'A lane change made this agent-approved test able to make a paid call; a person must approve it.');
    }

    /** The new paid-test exception is scoped to the advisor words and fixed lane. */
    private function agentApprovalAuthority(int $id): ?array
    {
        if ($this->isZeroPaid($id)) {
            return self::withLocalAnswer(self::AGENT_APPROVAL_RULING, 'zero_paid');
        }
        $test = $this->find($id);
        if ($test['kind'] !== 'advisor' || $test['slug'] !== 'showcase-advisor-chat-v1') {
            return null;
        }
        $lanes = DB::table('lab_test_lanes')->where('test_id', $id)->get();
        if ($lanes->isEmpty() || $lanes->contains(static fn (object $lane): bool => $lane->runtime !== 'php'
            || $lane->builder !== 'reference' || $lane->reference !== 'showcase-advisor-v1' || $lane->model !== null)) {
            return null;
        }

        return self::withLocalAnswer(self::ADVISOR_APPROVAL_RULING, 'advisor');
    }

    /** Retain private reply provenance without putting inbox identifiers in source. */
    private static function withLocalAnswer(array $ruling, string $name): array
    {
        $answer = config('local_deployment.data.approval_answers.'.$name);
        if ($answer === null) {
            return $ruling;
        }
        if (! is_string($answer) || trim($answer) === '') {
            throw new RuntimeException('Local approval reply provenance must be a non-empty string.');
        }

        // Keep the original serialized field order when private provenance exists.
        return ['question' => $ruling['question'], 'answer' => $answer] + $ruling;
    }

    private function auditApproval(int $id, string $actor, string $action, string $digest, ?string $ruling, string $note): void
    {
        $lanes = DB::table('lab_test_lanes')->where('test_id', $id)->orderBy('position')
            ->get(['runtime', 'builder', 'model', 'reference'])->map(fn (object $l): array => (array) $l)->all();
        DB::table('lab_test_approvals')->insert([
            'test_id' => $id, 'actor' => $actor, 'action' => $action, 'digest' => $digest, 'ruling' => $ruling,
            'lanes' => json_encode($lanes, JSON_UNESCAPED_SLASHES), 'note' => $note === '' ? null : $note, 'created_at' => now(),
        ]);
    }

    /**
     * Approve a test, recording who did. The route passes the signed-in owner;
     * a null approver is what every approval before 2026-11-07 has, and what
     * the briefs seeded by migrations carry, and the page says "not recorded".
     *
     * `approved_by` is only written when there is someone to write: the
     * migrations that seed approved briefs run before the column exists.
     *
     * @return array<string,mixed>
     */
    public function approve(int $id, ?int $approvedBy = null): array
    {
        return $this->transition($id, self::STATUS_AWAITING, self::STATUS_APPROVED, [
            'approved_at' => now(),
        ] + ($approvedBy === null ? [] : ['approved_by' => $approvedBy]));
    }

    /**
     * Delete a test and EVERYTHING it produced: every revision it superseded
     * (a row knows what it replaced, not what replaced it, so the chain is
     * walked back), their lanes, and every run of them with every file and row
     * those runs created, each through RunDeletion and audited like a run
     * delete.
     *
     * All or nothing: if ANY of those runs would be refused (still running, a
     * certificate's evidence, judged, ...), nothing is deleted and every
     * reason is in the exception. `lab:test-delete` and the test page share it.
     *
     * @param  'cli'|'ui'  $via
     * @return array{runs:int, files:int, revisions:int}
     *
     * @throws TestNotDeletable
     */
    public function delete(int $id, string $via = 'ui', ?string $actor = null): array
    {
        $deletion = app(RunDeletion::class);
        $plan = $deletion->planTest($id);
        if ($plan['refusals'] !== []) {
            throw new TestNotDeletable($id, $plan['refusals']);
        }

        $removed = ['runs' => 0, 'files' => 0];
        foreach ($plan['runs'] as $run) {
            $summary = $deletion->delete((int) $run['run']['id'], $via, $actor, 'deleting test #'.$id);
            $removed['runs']++;
            $removed['files'] += $summary['files'];
        }

        foreach ($plan['tests'] as $testId) {
            DB::table('lab_test_lanes')->where('test_id', $testId)->delete();
            Benchmarks::forgetTest($testId);
            DB::table('lab_tests')->where('id', $testId)->delete();
        }

        return $removed + ['revisions' => count($plan['tests'])];
    }

    /** @return array<string,mixed> */
    public function find(int $id): array
    {
        $row = DB::table('lab_tests')->find($id);

        if ($row === null) {
            throw new RuntimeException("No such test: {$id}");
        }

        return self::shape($row);
    }

    /**
     * A lab's current tests, newest first. Superseded revisions are left out:
     * the list is what can be reviewed or run, and the chain is on each page.
     *
     * @return list<array<string,mixed>>
     */
    public function forLab(string $lab): array
    {
        return DB::table('lab_tests')
            ->where('lab', $lab)
            ->where('status', '!=', self::STATUS_SUPERSEDED)
            ->orderByDesc('id')
            ->get()
            ->map(self::shape(...))
            ->all();
    }

    /**
     * Every approved test in a lab, which is all a run may resolve.
     *
     * @return list<array<string,mixed>>
     */
    public function approved(string $lab): array
    {
        return DB::table('lab_tests')
            ->where('lab', $lab)
            ->where('status', self::STATUS_APPROVED)
            ->orderBy('id')
            ->get()
            ->map(self::shape(...))
            ->all();
    }

    /** A test by its built-in handle (`intake-triage`), or null. */
    public function findBySlug(string $slug): ?array
    {
        $row = DB::table('lab_tests')->where('slug', $slug)->first();

        return $row === null ? null : self::shape($row);
    }

    /**
     * A test by id, key (`test-12`) or built-in slug -- the three ways a person,
     * a CLI invocation and an older report name one.
     *
     * @return array<string,mixed>|null
     */
    public function resolve(string $handle): ?array
    {
        $id = ctype_digit($handle) ? (int) $handle : self::idFromKey($handle);

        if ($id !== null) {
            try {
                return $this->find($id);
            } catch (RuntimeException) {
                return null;
            }
        }

        return $this->findBySlug($handle);
    }

    /**
     * Every kind the flow lab's APPROVED tests commit to covering.
     *
     * A draft nobody approved is an expectation nobody agreed to; a lab that
     * counted those would measure the model's opinion of itself.
     *
     * @return list<string>
     */
    public function committedKinds(): array
    {
        $kinds = [];

        foreach ($this->approved(TestSpec::LAB_FLOW) as $test) {
            foreach ($test['must_use_kinds'] as $kind) {
                $kinds[] = (string) $kind;
            }
        }

        $kinds = array_values(array_unique($kinds));
        sort($kinds);

        return $kinds;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 12): array
    {
        return DB::table('lab_tests')
            ->where('status', '!=', self::STATUS_SUPERSEDED)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(self::shape(...))
            ->all();
    }

    /** @return array<string,mixed> */
    public static function shape(object $r): array
    {
        $a = (array) $r;
        $a['id'] = (int) $a['id'];
        $a['key'] = self::key($a['id']);
        $a['revision'] = (int) $a['revision'];
        $a['expects_pause'] = (bool) $a['expects_pause'];
        $a['must_use_kinds'] = json_decode((string) ($a['must_use_kinds'] ?? '[]'), true) ?: [];
        $a['reference_ids'] = array_map('intval', json_decode((string) ($a['reference_ids'] ?? '[]'), true) ?: []);
        $a['input'] = isset($a['input']) ? (json_decode((string) $a['input'], true) ?: []) : [];
        $a['reference_graph'] = isset($a['reference_graph']) ? json_decode((string) $a['reference_graph'], true) : null;
        $a['slug'] = $a['slug'] ?? null;
        $a['supersedes_id'] = $a['supersedes_id'] === null ? null : (int) $a['supersedes_id'];
        // Agent approval (owner ruling LabTests::AGENT_APPROVAL_RULING): who, and under which ruling.
        $a['approved_by_agent'] = $a['approved_by_agent'] ?? null;
        $a['approval_ruling'] = isset($a['approval_ruling']) ? json_decode((string) $a['approval_ruling'], true) : null;
        $a['url'] = '/tests/'.$a['id'];

        return $a;
    }

    /** The spec a stored row was drafted from, so its digest can be checked. */
    public static function specOf(array $test): TestSpec
    {
        return new TestSpec(
            lab: (string) $test['lab'],
            title: (string) $test['title'],
            brief: (string) $test['brief'],
            structural: (string) $test['structural'],
            semantic: (string) $test['semantic'],
            kind: $test['kind'] === null ? null : (string) $test['kind'],
            mustUseKinds: array_map('strval', $test['must_use_kinds']),
            expectsPause: (bool) $test['expects_pause'],
            referenceIds: $test['reference_ids'],
            input: $test['input'] ?? [],
        );
    }

    /** @return array<string,mixed> */
    private function row(TestSpec $spec): array
    {
        return [
            'lab' => $spec->lab,
            'title' => $spec->title,
            'kind' => $spec->kind,
            'brief' => $spec->brief,
            'structural' => $spec->structural,
            'semantic' => $spec->semantic,
            'must_use_kinds' => json_encode(array_values($spec->mustUseKinds)),
            'expects_pause' => $spec->expectsPause,
            'reference_ids' => json_encode(array_values($spec->referenceIds)),
            'input' => $spec->input === [] ? null : json_encode($spec->input),
            'digest' => $spec->digest(),
        ];
    }

    /**
     * Move a test one step through the gate, and say plainly when it cannot.
     *
     * The update is conditioned on the status it expects, so a double click or a
     * stale page cannot skip a step: approving something that was never put up
     * for approval matches no row and is refused.
     *
     * @param  array<string,mixed>  $stamp
     * @return array<string,mixed>
     */
    private function transition(int $id, string $from, string $to, array $stamp): array
    {
        $current = $this->find($id);

        $updated = DB::table('lab_tests')
            ->where('id', $id)
            ->where('status', $from)
            ->update($stamp + ['status' => $to, 'updated_at' => now()]);

        if ($updated === 0) {
            throw new RuntimeException(sprintf(
                'Test #%d is %s; only a %s test can become %s.',
                $id,
                $current['status'],
                $from,
                $to,
            ));
        }

        return $this->find($id);
    }
}
