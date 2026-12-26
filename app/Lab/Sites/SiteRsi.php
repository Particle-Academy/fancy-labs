<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Jobs\AdvanceSiteRsiJob;
use App\Lab\Docs\SpendLedger;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use FancyCms\Agent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/** Durable sessions and passes. Every measurement is an ordinary lab run. */
final readonly class SiteRsi
{
    public function __construct(private SiteGuideSource $guides, private SiteImproverGateway $improver) {}

    public function start(int $proofRunId, string $buildModel): array
    {
        $root = 'sites-run:'.$proofRunId;
        $existing = DB::table('site_rsi_sessions')->where('budget_session', $root)->first();
        if ($existing !== null) {
            if ($existing->build_model !== $buildModel) {
                throw new SiteRefused('rsi_model_changed');
            }

            // A restarted request reads its durable state; it never requeues work.
            return $this->find($existing->id);
        }
        if ((new SiteReviewerProof)->inspect($proofRunId)['state'] !== 'passed') {
            throw new SiteRefused('reviewer_unproven');
        }
        $proof = (new LabRuns)->find($proofRunId);
        $version = $this->guides->current();
        // RSI promotes guide changes into releases; a lab-installed candidate is not one.
        if ($version->isCandidate()) {
            throw new SiteRefused('rsi_candidate_not_released');
        }
        $first = $proof['lanes'][0];
        if (hash('sha256', json_encode($first['stack'], JSON_THROW_ON_ERROR)) !== $version->stackHash) {
            throw new SiteRefused('reviewer_proof_stale');
        }
        $reviewModel = (string) config('lab.site_reviewer_model');
        if ($first['report']['site']['review_model'] !== $reviewModel) {
            throw new SiteRefused('rsi_model_changed');
        }
        foreach ($proof['lanes'] as $lane) {
            if (($lane['report']['site']['budget_session'] ?? null) !== $root) {
                throw new SiteRefused('rsi_context_mismatch');
            }
        }
        (new SiteSpendBudget($root, 'rsi-preflight', $buildModel))->assertConfigured();
        (new SiteSpendBudget($root, 'rsi-preflight', $reviewModel, 'site_review'))->assertConfigured();
        $dataset = [];
        $proofTest = (new LabTests)->find((int) $proof['test_id']);
        $images = $proofTest['slug'] === ReferencePages::IMAGE_BRIEF;
        $briefs = $images ? SiteBriefImages::briefs() : require database_path('data/site_briefs.php');
        foreach ($briefs as $brief) {
            $test = (new LabTests)->findBySlug($brief['slug']);
            if ($test === null) {
                throw new SiteRefused('rsi_dataset_missing');
            }
            LabRuns::assertRunnable($test['id']);
            $manifest = DB::table('site_asset_sets')->where('brief_digest', $test['digest'])->value('sha256');
            if ($images && $manifest === null) {
                throw new SiteRefused('rsi_dataset_missing');
            }
            $dataset[] = ['test_id' => $test['id'], 'slug' => $brief['slug'], 'digest' => $test['digest'], 'split' => $brief['set'],
                'asset_manifest' => $manifest];
        }
        $splits = array_count_values(array_column($dataset, 'split'));
        ksort($splits);
        if ($splits !== ['dev' => 9, 'heldout' => 3] || count(array_unique(array_column($dataset, 'test_id'))) !== 12) {
            throw new SiteRefused('rsi_dataset_changed');
        }
        $sessionId = (string) Str::uuid();
        $passId = DB::transaction(function () use ($sessionId, $proofRunId, $root, $buildModel, $reviewModel, $dataset, $version): int {
            DB::table('site_rsi_sessions')->insert([
                'id' => $sessionId, 'proof_run_id' => $proofRunId, 'budget_session' => $root,
                'build_model' => $buildModel, 'review_model' => $reviewModel,
                'dataset_json' => json_encode($dataset, JSON_THROW_ON_ERROR), 'state' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $passId = DB::table('site_rsi_passes')->insertGetId([
                'session_id' => $sessionId, 'number' => 1, 'kind' => 'baseline', 'state' => 'queuing',
                'guide' => $version->guide, 'guide_hash' => $version->guideHash,
                'package_version' => $version->version, 'package_reference' => $version->reference,
                'stack_json' => json_encode($version->stack, JSON_THROW_ON_ERROR), 'stack_hash' => $version->stackHash,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('site_rsi_sessions')->where('id', $sessionId)->update(['accepted_pass_id' => $passId]);

            return $passId;
        });
        $this->queuePass($passId);

        return $this->find($sessionId);
    }

    /** Read the stored artifacts; this never calls a model to fill missing evidence. */
    public function assess(int $passId): array
    {
        $pass = $this->pass($passId);
        $session = $this->session($pass->session_id);
        if ($pass->state !== 'running' || $session->state !== 'active') {
            return $this->find($session->id);
        }
        if (DB::table('site_rsi_runs as rr')->join('lab_runs as r', 'r.id', '=', 'rr.run_id')
            ->where('rr.pass_id', $passId)->where('r.state', 'running')->exists()) {
            return $this->find($session->id);
        }
        $samples = $this->samples($pass);
        $summary = SiteRsiDecision::summary($samples);
        if ($pass->kind === 'baseline') {
            $valid = $summary !== null;
            $decision = ['accepted' => null, 'reasons' => [$valid ? 'baseline_ready' : 'baseline_unjudged'], 'statistics' => $summary];
            $passState = $valid ? 'ready' : 'failed';
            $sessionState = $valid ? 'awaiting_proposal' : 'failed';
            $acceptedId = $session->accepted_pass_id;
        } elseif ($pass->kind === 'confirmation') {
            $valid = SiteRsiDecision::atBar($samples);
            $decision = ['accepted' => $valid, 'reasons' => [$valid ? 'confirmation_at_bar' : 'confirmation_below_bar'], 'statistics' => $summary];
            $passState = $valid ? 'confirmed' : 'failed';
            $sessionState = $valid ? 'awaiting_proposal' : 'failed';
            $acceptedId = $session->accepted_pass_id;
        } else {
            $baseline = $this->pass((int) $pass->baseline_pass_id);
            $comparison = SiteRsiDecision::compare($this->samples($baseline), $samples);
            $decision = $comparison->toArray();
            $passState = $comparison->accepted ? 'accepted' : 'rejected';
            $sessionState = $comparison->accepted ? 'awaiting_proposal' : 'rollback_required';
            $acceptedId = $comparison->accepted ? $passId : $session->accepted_pass_id;
        }
        DB::transaction(function () use ($session, $passId, $passState, $sessionState, $acceptedId, $decision): void {
            $current = DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
            if ($current->state !== 'active' || (int) $current->accepted_pass_id !== (int) $session->accepted_pass_id) {
                return;
            }
            $changed = DB::table('site_rsi_passes')->where('id', $passId)->where('state', 'running')->update([
                'state' => $passState, 'decision_json' => json_encode($decision, JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);
            if ($changed !== 0) {
                DB::table('site_rsi_sessions')->where('id', $session->id)->update([
                    'state' => $sessionState, 'accepted_pass_id' => $acceptedId, 'updated_at' => now(),
                ]);
                if ($sessionState === 'awaiting_proposal' && $this->stable($session->id)) {
                    DB::table('site_rsi_sessions')->where('id', $session->id)->update(['state' => 'complete', 'updated_at' => now()]);
                }
            }
        });

        return $this->find($session->id);
    }

    /** A single priced improver call sees only development evidence. */
    public function propose(int $passId): array
    {
        $pass = $this->pass($passId);
        $session = $this->session($pass->session_id);
        if (in_array($session->state, ['awaiting_candidate', 'capability_gap', 'proposing'], true)) {
            return $this->find($session->id);
        }
        if ($session->state !== 'awaiting_proposal' || (int) $session->accepted_pass_id !== $passId) {
            throw new SiteRefused('rsi_phase_closed');
        }
        $this->assertInstalled($pass);
        $development = $this->development($pass);
        DB::transaction(function () use ($session, $passId): void {
            $current = DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
            if ($current->state !== 'awaiting_proposal' || (int) $current->accepted_pass_id !== $passId) {
                throw new SiteRefused('rsi_phase_closed');
            }
            DB::table('site_rsi_sessions')->where('id', $session->id)->update(['state' => 'proposing', 'updated_at' => now()]);
            DB::table('site_rsi_passes')->where('id', $passId)->increment('proposal_number', 1, ['state' => 'proposing', 'updated_at' => now()]);
        });
        $pass = $this->pass($passId);
        $guard = function () use ($session, $pass): void {
            $current = $this->session($session->id);
            $currentPass = $this->pass($pass->id);
            if ($current->state !== 'proposing' || (int) $current->accepted_pass_id !== (int) $pass->id
                || $currentPass->state !== 'proposing' || (int) $currentPass->proposal_number !== (int) $pass->proposal_number) {
                throw new SiteRefused('rsi_phase_closed');
            }
            $this->assertInstalled($pass);
        };
        $budget = new GuardedSiteBudget(new SiteSpendBudget($session->budget_session,
            'rsi-improve:'.$passId.':'.$pass->proposal_number, $session->review_model, 'site_improve'), $guard);
        try {
            $answer = $this->improver->propose($pass->guide, Agent::describe(), $development, $session->review_model, $budget);
            $proposal = SiteImprovement::parse($answer, $pass->guide, array_column($development, 'lane_id'));
            if ($proposal->candidateGuide !== null && DB::table('site_rsi_passes')->where('session_id', $session->id)
                ->where('guide_hash', hash('sha256', $proposal->candidateGuide))->exists()) {
                throw new SiteRefused('rsi_repeated_candidate');
            }
            $state = $proposal->kind === 'guide_edit' ? 'awaiting_candidate' : 'capability_gap';
            DB::transaction(function () use ($session, $pass, $proposal, $state): void {
                $current = DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
                if ($current->state !== 'proposing' || (int) $current->accepted_pass_id !== (int) $pass->id
                    || $this->pass($pass->id)->state !== 'proposing') {
                    throw new SiteRefused('rsi_phase_closed');
                }
                DB::table('site_rsi_passes')->where('id', $pass->id)->where('state', 'proposing')->update([
                    'proposal_json' => json_encode($proposal->toArray(), JSON_THROW_ON_ERROR),
                    'state' => $proposal->kind === 'guide_edit' ? 'proposal_ready' : 'capability_gap', 'updated_at' => now(),
                ]);
                DB::table('site_rsi_sessions')->where('id', $session->id)->where('state', 'proposing')->update(['state' => $state, 'updated_at' => now()]);
            });
        } catch (Throwable $error) {
            // No silent resampling. An unknown call keeps its pending reservation.
            $code = $error instanceof SiteRefused ? $error->reason : ($error instanceof SiteBudgetRefused ? $error->code() : 'improver_failed');
            DB::transaction(function () use ($session, $passId, $code): void {
                DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
                DB::table('site_rsi_passes')->where('id', $passId)->where('state', 'proposing')
                    ->update(['state' => 'proposal_failed', 'failure_code' => $code, 'updated_at' => now()]);
                DB::table('site_rsi_sessions')->where('id', $session->id)->where('state', 'proposing')
                    ->update(['state' => 'failed', 'updated_at' => now()]);
            });
            throw $error;
        }

        return $this->find($session->id);
    }

    /** The package is installed by the publisher, never patched inside this app. */
    public function trial(int $parentId): array
    {
        $parent = $this->pass($parentId);
        $session = $this->session($parent->session_id);
        $existing = DB::table('site_rsi_passes')->where('baseline_pass_id', $parentId)
            ->where('source_proposal_number', $parent->proposal_number)->exists();
        if ($existing) {
            return $this->find($session->id);
        }
        if ($session->state !== 'awaiting_candidate' || (int) $session->accepted_pass_id !== $parentId || $parent->proposal_json === null) {
            throw new SiteRefused('rsi_phase_closed');
        }
        $development = $this->development($parent);
        $proposal = SiteImprovement::parse(json_decode($parent->proposal_json, true, flags: JSON_THROW_ON_ERROR), $parent->guide, array_column($development, 'lane_id'));
        $version = $this->guides->current();
        if ($version->isCandidate() || $proposal->candidateGuide === null || $version->guide !== $proposal->candidateGuide
            || $version->reference === $parent->package_reference || ltrim($version->version, 'v') === ltrim($parent->package_version, 'v')) {
            throw new SiteRefused('rsi_candidate_not_released');
        }
        $oldStack = json_decode($parent->stack_json, true, flags: JSON_THROW_ON_ERROR);
        foreach (['capturer', 'harness', 'instrument_hash', 'pricing_hash', 'builder_policy_hash'] as $key) {
            if (($oldStack[$key] ?? null) !== ($version->stack[$key] ?? null)) {
                throw new SiteRefused('rsi_instrument_changed');
            }
        }
        $passId = $this->createPass($session, $version, 'trial', $parentId, $parent->proposal_number, $parent->proposal_json);
        $this->queuePass($passId);

        return $this->find($session->id);
    }

    public function reverted(string $sessionId): array
    {
        $session = $this->session($sessionId);
        if ($session->state !== 'rollback_required') {
            throw new SiteRefused('rsi_phase_closed');
        }
        $accepted = $this->pass((int) $session->accepted_pass_id);
        try {
            $this->assertInstalled($accepted);
        } catch (SiteRefused) {
            throw new SiteRefused('rsi_revert_pending');
        }
        DB::transaction(function () use ($sessionId, $accepted): void {
            $current = DB::table('site_rsi_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            if ($current->state !== 'rollback_required' || (int) $current->accepted_pass_id !== (int) $accepted->id) {
                throw new SiteRefused('rsi_phase_closed');
            }
            DB::table('site_rsi_passes')->where('id', $accepted->id)->update(['state' => 'ready', 'updated_at' => now()]);
            DB::table('site_rsi_sessions')->where('id', $sessionId)->where('state', 'rollback_required')->update(['state' => 'awaiting_proposal', 'updated_at' => now()]);
        });
        AdvanceSiteRsiJob::dispatch($sessionId);

        return $this->find($sessionId);
    }

    public function confirm(string $sessionId): array
    {
        $session = $this->session($sessionId);
        $accepted = $this->pass((int) $session->accepted_pass_id);
        if ($session->state !== 'awaiting_proposal' || ! SiteRsiDecision::atBar($this->samples($accepted))) {
            throw new SiteRefused('rsi_confirmation_unavailable');
        }
        $version = $this->assertInstalled($accepted);
        $passId = $this->createPass($session, $version, 'confirmation', (int) $accepted->id);
        $this->queuePass($passId);

        return $this->find($sessionId);
    }

    /** Continue only an existing session. Published candidate installation is external. */
    public function advance(string $sessionId): array
    {
        $session = $this->session($sessionId);
        try {
            if ($session->state === 'active') {
                $pass = DB::table('site_rsi_passes')->where('session_id', $sessionId)->orderByDesc('number')->first();
                $this->assess((int) $pass->id);
            }
            $session = $this->session($sessionId);
            if ($session->state === 'awaiting_proposal') {
                $accepted = $this->pass((int) $session->accepted_pass_id);
                if (SiteRsiDecision::atBar($this->samples($accepted))) {
                    return $this->confirm($sessionId);
                }

                return $this->propose((int) $accepted->id);
            }
        } catch (SiteRefused $error) {
            // Another coordinator may have claimed the phase while this job read.
            if (! in_array($error->reason, ['rsi_phase_closed', 'rsi_confirmation_unavailable'], true)) {
                $this->halt($sessionId, $error->reason);
                throw $error;
            }
        } catch (Throwable $error) {
            $this->halt($sessionId, $error instanceof SiteBudgetRefused ? $error->code() : 'rsi_coordinator_failed');
            throw $error;
        }

        return $this->find($sessionId);
    }

    /** Close future admissions; an in-flight admitted call still records its bill. */
    public function halt(string $sessionId, string $code = 'stopped_by_operator'): array
    {
        if (strlen($code) > 96 || preg_match('/\A[a-z_]+\z/', $code) !== 1) {
            throw new SiteRefused('rsi_failure_code_invalid');
        }
        DB::transaction(function () use ($sessionId, $code): void {
            $session = DB::table('site_rsi_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            if ($session === null) {
                throw new SiteRefused('rsi_session_missing');
            }
            if (in_array($session->state, ['complete', 'stopped'], true)) {
                return;
            }
            DB::table('site_rsi_sessions')->where('id', $sessionId)->update([
                'state' => $code === 'stopped_by_operator' ? 'stopped' : 'failed', 'updated_at' => now(),
            ]);
            DB::table('site_rsi_passes')->where('session_id', $sessionId)->whereIn('state', ['queuing', 'running', 'proposing'])
                ->update(['state' => $code === 'stopped_by_operator' ? 'stopped' : 'failed', 'failure_code' => $code, 'updated_at' => now()]);
        });
        foreach (DB::table('site_rsi_runs as rr')->join('site_rsi_passes as p', 'p.id', '=', 'rr.pass_id')
            ->join('lab_runs as r', 'r.id', '=', 'rr.run_id')->where('p.session_id', $sessionId)->where('r.state', 'running')->pluck('r.id') as $runId) {
            (new LabRuns)->cancel((int) $runId);
        }

        return $this->find($sessionId);
    }

    private function createPass(object $session, SiteGuideVersion $version, string $kind, int $baselineId, ?int $proposalNumber = null, ?string $proposalJson = null): int
    {
        return DB::transaction(function () use ($session, $version, $kind, $baselineId, $proposalNumber, $proposalJson): int {
            $current = DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
            $expectedState = $kind === 'trial' ? 'awaiting_candidate' : 'awaiting_proposal';
            if ($current->state !== $expectedState || (int) $current->accepted_pass_id !== $baselineId) {
                throw new SiteRefused('rsi_phase_closed');
            }
            $number = (int) DB::table('site_rsi_passes')->where('session_id', $session->id)->max('number') + 1;
            $id = DB::table('site_rsi_passes')->insertGetId([
                'session_id' => $session->id, 'number' => $number, 'kind' => $kind, 'baseline_pass_id' => $baselineId,
                'source_proposal_number' => $proposalNumber, 'proposal_json' => $proposalJson, 'state' => 'queuing',
                'guide' => $version->guide, 'guide_hash' => $version->guideHash, 'package_version' => $version->version,
                'package_reference' => $version->reference, 'stack_json' => json_encode($version->stack, JSON_THROW_ON_ERROR),
                'stack_hash' => $version->stackHash, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('site_rsi_sessions')->where('id', $session->id)->update(['state' => 'active', 'updated_at' => now()]);

            return $id;
        });
    }

    private function queuePass(int $passId): void
    {
        $pass = $this->pass($passId);
        $session = $this->session($pass->session_id);
        try {
            foreach (json_decode($session->dataset_json, true, flags: JSON_THROW_ON_ERROR) as $entry) {
                (new LabRuns)->adhoc($entry['test_id'], [['runtime' => 'php', 'builder' => 'model', 'model' => $session->build_model]],
                    siteContext: new SiteRunContext($passId));
            }
            DB::transaction(function () use ($session, $passId): void {
                $current = DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
                if ($current->state !== 'active' || $this->pass($passId)->state !== 'queuing') {
                    throw new SiteRefused('rsi_pass_closed');
                }
                DB::table('site_rsi_passes')->where('id', $passId)->update(['state' => 'running', 'updated_at' => now()]);
            });
        } catch (Throwable $error) {
            DB::transaction(function () use ($session, $passId): void {
                DB::table('site_rsi_sessions')->where('id', $session->id)->lockForUpdate()->first();
                DB::table('site_rsi_passes')->where('id', $passId)->whereIn('state', ['queuing', 'running'])
                    ->update(['state' => 'failed', 'failure_code' => 'rsi_queue_failed', 'updated_at' => now()]);
                DB::table('site_rsi_sessions')->where('id', $session->id)->where('state', 'active')
                    ->update(['state' => 'failed', 'updated_at' => now()]);
            });
            throw $error;
        }
        // Sync queues can settle all lanes while this pass is still 'queuing'.
        AdvanceSiteRsiJob::dispatch($session->id);
    }

    private function development(object $pass): array
    {
        if (SiteRsiDecision::summary($this->samples($pass)) === null) {
            throw new SiteRefused('rsi_evidence_invalid');
        }
        $out = [];
        foreach (DB::table('site_rsi_runs')->where('pass_id', $pass->id)->where('split', 'dev')->orderBy('run_id')->get() as $link) {
            $run = (new LabRuns)->find((int) $link->run_id);
            $lane = $run['lanes'][0];
            $review = RecordedSiteReview::fromLane($lane);
            $out[] = ['lane_id' => $lane['id'], 'split' => 'dev', 'test_id' => (int) $link->test_id,
                'dimensions' => $review->dimensions, 'gates' => $review->gatesHit, 'defects' => $review->defects, 'summary' => $review->summary];
        }
        if (count($out) !== 9) {
            throw new SiteRefused('rsi_dataset_changed');
        }

        return $out;
    }

    private function samples(object $pass): array
    {
        $session = $this->session($pass->session_id);
        $dataset = collect(json_decode($session->dataset_json, true, flags: JSON_THROW_ON_ERROR))->keyBy('test_id');
        $links = DB::table('site_rsi_runs')->where('pass_id', $pass->id)->orderBy('run_id')->get();
        if ($links->count() !== 12) {
            return [];
        }
        $samples = [];
        foreach ($links as $link) {
            $run = (new LabRuns)->find((int) $link->run_id);
            $lane = $run['lanes'][0] ?? null;
            $expected = $dataset->get($link->test_id);
            if ($lane === null) {
                return [];
            }
            $correct = $expected !== null && $run['digest'] === $expected['digest'] && $link->split === $expected['split']
                && count($run['lanes']) === 1 && $lane['builder'] === 'model' && $lane['model'] === $session->build_model
                && ($lane['report']['site']['review_model'] ?? null) === $session->review_model && $run['state'] === 'done'
                && in_array($lane['status'], ['clean', 'failed'], true)
                && hash('sha256', json_encode($lane['stack'], JSON_THROW_ON_ERROR)) === $pass->stack_hash;
            try {
                $review = $correct ? RecordedSiteReview::fromLane($lane) : SiteVerdict::notJudged('The recorded context changed.');
            } catch (InvalidArgumentException|UnexpectedValueException) {
                $review = SiteVerdict::notJudged('Saved review/capture evidence is incomplete.');
            }
            $ledger = DB::table('spend_ledger')->where('session', $session->budget_session)->where('subject', 'lane-'.$lane['id'])->where('purpose', 'site_build');
            $cost = ! (clone $ledger)->exists() || (clone $ledger)->whereNull('cost_usd')->exists() ? null : round((float) (clone $ledger)->sum('cost_usd'), 6);
            $samples[] = new SiteRsiSample((int) $link->test_id, $run['digest'], $link->split, (string) $lane['model'],
                (string) ($lane['report']['site']['review_model'] ?? ''), $review, $cost);
        }

        return $samples;
    }

    private function stable(string $sessionId): bool
    {
        $passes = [];
        foreach (DB::table('site_rsi_passes')->where('session_id', $sessionId)->whereNotNull('decision_json')->orderByDesc('number')->limit(3)->get()->reverse() as $pass) {
            $passes[] = ['guide_hash' => $pass->guide_hash, 'stack_hash' => $pass->stack_hash, 'samples' => $this->samples($pass)];
        }

        return SiteRsiDecision::stable($passes);
    }

    private function assertInstalled(object $pass): SiteGuideVersion
    {
        $version = $this->guides->current();
        if ($version->guideHash !== $pass->guide_hash || $version->reference !== $pass->package_reference || $version->stackHash !== $pass->stack_hash) {
            throw new SiteRefused('rsi_candidate_changed');
        }

        return $version;
    }

    private function pass(int $id): object
    {
        return DB::table('site_rsi_passes')->where('id', $id)->first() ?? throw new SiteRefused('rsi_pass_missing');
    }

    private function session(string $id): object
    {
        return DB::table('site_rsi_sessions')->where('id', $id)->first() ?? throw new SiteRefused('rsi_session_missing');
    }

    public function find(string $sessionId): array
    {
        $row = DB::table('site_rsi_sessions')->where('id', $sessionId)->first();
        if ($row === null) {
            throw new SiteRefused('rsi_session_missing');
        }
        $passes = [];
        foreach (DB::table('site_rsi_passes')->where('session_id', $sessionId)->orderBy('number')->get() as $pass) {
            $runs = DB::table('site_rsi_runs as rr')->join('lab_runs as r', 'r.id', '=', 'rr.run_id')->where('rr.pass_id', $pass->id)
                ->orderBy('rr.run_id')->get(['r.id', 'r.state', 'rr.test_id', 'rr.split'])->map(static fn (object $r): array => [
                    'id' => (int) $r->id, 'state' => $r->state, 'test_id' => (int) $r->test_id, 'split' => $r->split, 'url' => '/runs/'.$r->id,
                ])->all();
            $passes[] = ['id' => (int) $pass->id, 'number' => (int) $pass->number, 'kind' => $pass->kind, 'state' => $pass->state,
                'proposal_number' => (int) $pass->proposal_number, 'source_proposal_number' => $pass->source_proposal_number === null ? null : (int) $pass->source_proposal_number,
                'failure_code' => $pass->failure_code,
                'guide_hash' => $pass->guide_hash, 'package_version' => $pass->package_version,
                'package_reference' => $pass->package_reference, 'stack_hash' => $pass->stack_hash,
                'proposal' => $pass->proposal_json === null ? null : json_decode($pass->proposal_json, true, flags: JSON_THROW_ON_ERROR),
                'decision' => $pass->decision_json === null ? null : json_decode($pass->decision_json, true, flags: JSON_THROW_ON_ERROR),
                'runs' => $runs];
        }

        $cap = config('lab.budget.sites.session_usd');
        $validCap = (is_int($cap) || is_float($cap)) && is_finite((float) $cap) && $cap >= 0.000001 && $cap < 1_000_000;
        $spend = ['total_usd' => (new SpendLedger)->total($row->budget_session),
            'pending_usd' => (int) DB::table('site_budget_calls')->where('session', $row->budget_session)->whereNull('actual_micros')->sum('reserved_micros') / 1_000_000,
            'unpriced_calls' => (new SpendLedger)->unpriced($row->budget_session),
            'cap_usd' => $validCap ? floor($cap * 1_000_000) / 1_000_000 : null];
        foreach (['site_build', 'site_review', 'site_improve'] as $purpose) {
            $spend[$purpose.'_usd'] = round((float) DB::table('spend_ledger')->where('session', $row->budget_session)->where('purpose', $purpose)->sum('cost_usd'), 6);
        }
        $spend['reservation_charges'] = SiteReservationCharges::forSession($row->budget_session);

        return ['id' => $row->id, 'state' => $row->state, 'budget_session' => $row->budget_session, 'spend' => $spend,
            'build_model' => $row->build_model, 'review_model' => $row->review_model,
            'accepted_pass_id' => $row->accepted_pass_id === null ? null : (int) $row->accepted_pass_id, 'passes' => $passes];
    }

    /** Bounded read-only navigation, without loading every pass and run. */
    public static function recent(): array
    {
        return DB::table('site_rsi_sessions')->orderByDesc('created_at')->orderByDesc('id')->limit(20)
            ->get(['id', 'state', 'build_model'])->map(static fn (object $row): array => (array) $row)->all();
    }
}
