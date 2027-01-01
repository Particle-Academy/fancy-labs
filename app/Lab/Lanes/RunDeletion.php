<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Sites\SiteRsiScope;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deleting a lab run, and every file THAT run wrote (owner, 2026-11-13).
 * `lab:run-delete` and the run room's "Delete run" both go through here, so
 * they cannot disagree about what a delete removes or when it is refused.
 *
 * ## What a run owns
 *
 * Rows: the run, its lanes and their activity; a website lane's page session,
 * page events, font pins and saved site configuration; its Charlotte session
 * (events, proposals, page) and the harness conversations scoped to it or to
 * the lane; its judging points, passes, scores, results, change requests and
 * round results; the run's own spend and budget sessions (`sites-run:<id>`,
 * `flow-lab-run-<id>`, never an RSI session shared by many runs).
 *
 * Files, each found from where its writer puts it:
 *
 *  - `site-captures/lane-<id>/` on the local disk (SiteLabRunner::storeCaptures)
 *  - `<kit_site.root>/runs/lane-<id>/` (KitSiteRunner, KitCopilotRunner,
 *    SidecarRunner and PasskeysRunner: screenshots, axe and inspector output,
 *    site.json, media, coverage, logs) and its server registration
 *  - `storage/app/lab-artifacts/<artifact_run>/` named by a documents lane's
 *    report (the documents, their renders and computed CSVs)
 *  - a judging point's `artifact_dir` (captures, HTML, inspection, gates)
 *
 * A file another run still names (an artifact directory two reports share) is
 * kept and listed as shared. Every path must sit inside the root it was
 * derived from, or it is not touched.
 *
 * Not on disk per run, so not here: the run log lives in the cache with a TTL;
 * lane scratch files are removed by LaneProcess as it goes; the golden kit host,
 * candidates, image sets and font objects are shared by every run; a flow lane's
 * [0L] learning is a finding with its own lifecycle, not an artifact.
 *
 * ## Refused
 *
 * A run still running (or with a lane queued or running); a run any lab
 * certificate cites as evidence (`tests[].run_id`, `known_red[].run_id`); a run
 * a reviewed Python coverage correction names as its evidence; a run
 * that is part of a site RSI session's evidence; a run whose judging point a
 * calibration measured. Each refusal is a sentence the UI shows as it is.
 */
final class RunDeletion
{
    /**
     * Everything a delete of this run would remove, and why it would be refused.
     *
     * @return array{run: array<string,mixed>, refusals: list<string>, rows: array<string,int>, paths: list<array{path:string, kind:string, files:int, bytes:int}>, shared: list<array{path:string, why:string}>, spend_usd: float}
     */
    public function plan(int $runId): array
    {
        $run = DB::table('lab_runs')->find($runId);
        if ($run === null) {
            throw new RuntimeException("No such run: {$runId}");
        }
        $owned = $this->owned($run);

        $rows = [];
        foreach ($owned['tables'] as $table => $query) {
            $rows[$table] = $query()->count();
        }

        return [
            'run' => ['id' => (int) $run->id, 'test_id' => (int) $run->test_id, 'lab' => (string) $run->lab, 'state' => (string) $run->state,
                'url' => '/runs/'.$run->id, 'test_url' => '/tests/'.$run->test_id],
            'refusals' => $this->refusals($run, $owned),
            'rows' => $rows,
            'paths' => $owned['paths'],
            'shared' => $owned['shared'],
            'spend_usd' => $owned['spend'],
        ];
    }

    /**
     * Delete the run, its rows and its files, and audit it.
     *
     * @param  'cli'|'ui'|'gc'  $via  gc: the storage sweep (App\Lab\Gc\LabGc)
     * @return array<string,mixed> the audit summary
     *
     * @throws RunNotDeletable
     * @throws RuntimeException no such run
     */
    public function delete(int $runId, string $via, ?string $actor = null, ?string $context = null): array
    {
        $plan = DB::transaction(function () use ($runId): array {
            $run = DB::table('lab_runs')->where('id', $runId)->lockForUpdate()->first();
            if ($run === null) {
                throw new RuntimeException("No such run: {$runId}");
            }
            $plan = $this->plan($runId);
            if ($plan['refusals'] !== []) {
                throw new RunNotDeletable($runId, $plan['refusals']);
            }
            // Listed parents first, deleted children first. The foreign keys that
            // cascade on Postgres are not enforced on every connection, so
            // nothing relies on them. (A LIKE wildcard in an artifact name can
            // only over-match, which keeps a directory as shared: the safe side.)
            foreach (array_reverse($this->owned($run)['tables'], true) as $query) {
                $query()->delete();
            }

            return $plan;
        });

        $removed = 0;
        $bytes = 0;
        $failed = [];
        foreach ($plan['paths'] as $path) {
            $ok = is_dir($path['path']) ? File::deleteDirectory($path['path']) : (! file_exists($path['path']) || @unlink($path['path']));
            if ($ok && ! file_exists($path['path'])) {
                $removed += $path['files'];
                $bytes += $path['bytes'];
            } else {
                $failed[] = $path['path'];
            }
        }

        $summary = [
            'run_id' => $runId,
            'label' => 'run #'.$runId.($context === null ? '' : ' ('.$context.')'),
            'test_id' => $plan['run']['test_id'],
            'lab' => $plan['run']['lab'],
            'rows' => $plan['rows'],
            'files' => $removed,
            'bytes' => $bytes,
            'paths' => array_column($plan['paths'], 'path'),
            'kept_shared' => $plan['shared'],
            'failed' => $failed,
            'spend_usd' => $plan['spend_usd'],
            'redirect' => $plan['run']['test_url'],
        ];
        DB::table('lab_run_deletions')->insert([
            'run_id' => $runId, 'test_id' => $plan['run']['test_id'], 'lab' => $plan['run']['lab'], 'via' => $via, 'actor' => $actor,
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'deleted_at' => now(),
        ]);

        return $summary;
    }

    /**
     * Deleting a TEST: every run of it and of every revision it superseded,
     * each planned as a run delete. One refused run refuses the whole test.
     *
     * @return array{tests: list<int>, runs: list<array<string,mixed>>, refusals: list<string>}
     */
    public function planTest(int $testId): array
    {
        $tests = [];
        $cursor = $testId;
        while ($cursor !== null && ($row = DB::table('lab_tests')->find($cursor)) !== null && ! in_array((int) $row->id, $tests, true)) {
            $tests[] = (int) $row->id;
            $cursor = $row->supersedes_id === null ? null : (int) $row->supersedes_id;
        }
        if ($tests === []) {
            throw new RuntimeException("No such test: {$testId}");
        }
        $runs = [];
        $refusals = [];
        foreach (DB::table('lab_runs')->whereIn('test_id', $tests)->orderBy('id')->pluck('id') as $runId) {
            $plan = $this->plan((int) $runId);
            $runs[] = $plan;
            array_push($refusals, ...$plan['refusals']);
        }

        return ['tests' => $tests, 'runs' => $runs, 'refusals' => $refusals];
    }

    /** @return list<array<string,mixed>> the audit, newest first */
    public static function audit(): array
    {
        return DB::table('lab_run_deletions')->orderByDesc('id')->get()->map(static fn (object $r): array => [
            'id' => (int) $r->id, 'run_id' => (int) $r->run_id, 'test_id' => $r->test_id === null ? null : (int) $r->test_id,
            'lab' => $r->lab, 'via' => $r->via, 'actor' => $r->actor, 'deleted_at' => (string) $r->deleted_at,
            'summary' => json_decode((string) $r->summary, true),
        ])->all();
    }

    /**
     * @return array{tables: array<string, Closure(): Builder>, paths: list<array{path:string, kind:string, files:int, bytes:int}>, shared: list<array{path:string, why:string}>, spend: float, laneIds: list<int>, pointIds: list<int>}
     */
    private function owned(object $run): array
    {
        $runId = (int) $run->id;
        $lanes = DB::table('lab_lanes')->where('run_id', $runId)->get();
        $laneIds = $lanes->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $sessions = DB::table('site_pages')->whereIn('lane_id', $laneIds)->whereNotNull('charlotte_session_id')->pluck('charlotte_session_id')->map('strval')->all();
        $points = DB::table('judging_points')->whereIn('lane_id', $laneIds)->get(['id', 'artifact_dir']);
        $pointIds = $points->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $passIds = DB::table('judging_passes')->whereIn('point_id', $pointIds)->pluck('id')->all();
        $threadIds = $this->threads($sessions, $laneIds);
        // A run's own budget sessions. An RSI-scoped run books into a session
        // shared with every other run of its pass, so those are never its own.
        $spendSessions = SiteRsiScope::forRun($runId) === null ? ['sites-run:'.$runId, 'flow-lab-run-'.$runId] : [];

        $tables = [
            'lab_runs' => fn () => DB::table('lab_runs')->where('id', $runId),
            'lab_lanes' => fn () => DB::table('lab_lanes')->where('run_id', $runId),
            'lab_lane_activities' => fn () => DB::table('lab_lane_activities')->whereIn('lane_id', $laneIds),
            'lab_site_configs' => fn () => DB::table('lab_site_configs')->where(fn ($q) => $q->where('run_id', $runId)->orWhereIn('lane_id', $laneIds)),
            'site_pages' => fn () => DB::table('site_pages')->whereIn('lane_id', $laneIds),
            'site_page_events' => fn () => DB::table('site_page_events')->whereIn('lane_id', $laneIds),
            'site_font_bindings' => fn () => DB::table('site_font_bindings')->whereIn('lane_id', $laneIds),
            'charlotte_sessions' => fn () => DB::table('charlotte_sessions')->whereIn('id', $sessions),
            'charlotte_events' => fn () => DB::table('charlotte_events')->whereIn('session_id', $sessions),
            'charlotte_proposals' => fn () => DB::table('charlotte_proposals')->whereIn('session_id', $sessions),
            'charlotte_pages' => fn () => DB::table('charlotte_pages')->where('tenant_key', 'flabs')->whereIn('page_key', array_map(static fn (int $id): string => 'lane-'.$id, $laneIds)),
            'harness_threads' => fn () => DB::table('harness_threads')->whereIn('id', $threadIds),
            'harness_thread_messages' => fn () => DB::table('harness_thread_messages')->whereIn('thread_id', $threadIds),
            'judging_points' => fn () => DB::table('judging_points')->whereIn('id', $pointIds),
            'judging_passes' => fn () => DB::table('judging_passes')->whereIn('id', $passIds),
            // judging_scores and judging_change_requests are append-only at the
            // database; a run that has any is refused (refusals()), so there are none to delete.
            'judging_results' => fn () => DB::table('judging_results')->whereIn('point_id', $pointIds),
            'judging_round_results' => fn () => DB::table('judging_round_results')->whereIn('lane_id', $laneIds),
            'spend_ledger' => fn () => DB::table('spend_ledger')->whereIn('session', $spendSessions),
            'site_budget_sessions' => fn () => DB::table('site_budget_sessions')->whereIn('session', $spendSessions),
            'site_budget_calls' => fn () => DB::table('site_budget_calls')->whereIn('session', $spendSessions),
        ];

        $paths = [];
        $shared = [];
        $add = static function (string $root, string $path, string $kind) use (&$paths): void {
            $real = realpath($path);
            $rootReal = realpath($root);
            if ($real === false || $rootReal === false || ! str_starts_with(strtolower($real), strtolower(rtrim($rootReal, '\\/')).DIRECTORY_SEPARATOR)) {
                return;
            }
            [$files, $bytes] = self::measure($real);
            $paths[] = ['path' => $real, 'kind' => $kind, 'files' => $files, 'bytes' => $bytes];
        };

        $disk = Storage::disk('local');
        $kitRoot = rtrim((string) config('lab.kit_site.root'), '/\\');
        $artifactsRoot = storage_path('app/lab-artifacts');
        foreach ($lanes as $lane) {
            $id = (int) $lane->id;
            $add($disk->path(''), $disk->path('site-captures/lane-'.$id), 'site captures');
            $runDir = $kitRoot.'/runs/lane-'.$id;
            $add($kitRoot.'/runs', $runDir, 'kit, sidecar or passkeys run directory');
            $add($kitRoot.'/servers', $kitRoot.'/servers/'.md5($runDir).'.json', 'kit server registration');

            $report = $lane->report === null ? [] : (json_decode((string) $lane->report, true) ?: []);
            $artifact = is_string($report['artifact_run'] ?? null) ? basename($report['artifact_run']) : '';
            if ($artifact !== '' && $artifact !== '.' && $artifact !== '..') {
                $others = DB::table('lab_lanes')->where('run_id', '!=', $runId)
                    ->whereRaw('CAST(report AS TEXT) LIKE ?', ['%"artifact_run":"'.$artifact.'"%'])
                    ->pluck('run_id')->unique()->values()->all();
                if ($others !== []) {
                    $shared[] = ['path' => $artifactsRoot.DIRECTORY_SEPARATOR.$artifact, 'why' => 'also named by run '.implode(', ', $others)];
                } else {
                    $add($artifactsRoot, $artifactsRoot.'/'.$artifact, 'documents written and rendered');
                }
            }
        }
        $judgingRoot = rtrim((string) config('judging.artifacts_root'), '/\\');
        foreach ($points as $point) {
            $others = DB::table('judging_points')->where('artifact_dir', $point->artifact_dir)->whereNotIn('id', $pointIds)->exists();
            if ($others) {
                $shared[] = ['path' => (string) $point->artifact_dir, 'why' => 'also a scoring point of another lane'];
            } else {
                $add($judgingRoot, (string) $point->artifact_dir, 'judging point artifacts');
            }
        }

        $spend = round((float) DB::table('spend_ledger')->whereIn('session', $spendSessions)->sum('cost_usd'), 6);

        return ['tables' => $tables, 'paths' => $paths, 'shared' => $shared, 'spend' => $spend, 'laneIds' => $laneIds, 'pointIds' => $pointIds];
    }

    /**
     * @param  array{laneIds: list<int>, pointIds: list<int>}  $owned
     * @return list<string>
     */
    private function refusals(object $run, array $owned): array
    {
        $runId = (int) $run->id;
        $refusals = [];
        $open = DB::table('lab_lanes')->where('run_id', $runId)->whereIn('status', ['queued', 'running'])->count();
        if ($run->state === 'running' || $open > 0) {
            $refusals[] = "Run {$runId} is still running".($open > 0 ? " ({$open} ".($open === 1 ? 'lane' : 'lanes').' queued or running)' : '')
                .'. Cancel it, or wait for it to finish, before deleting it.';
        }
        foreach ($this->certificatesCiting($runId) as $certificate) {
            $refusals[] = "Run {$runId} is evidence for the lab certificate {$certificate}. A certificate's evidence is kept, so this run cannot be deleted.";
        }
        foreach (PythonCoverageCorrections::citing($run) as $correction) {
            $refusals[] = "Run {$runId} is the evidence for the reviewed coverage correction {$correction}. Its package cannot be certified without it, so it is kept.";
        }
        if (DB::table('site_rsi_runs')->where('run_id', $runId)->exists() || DB::table('site_rsi_sessions')->where('proof_run_id', $runId)->exists()) {
            $refusals[] = "Run {$runId} is part of a site RSI session's evidence, which compares it with other runs. It is kept.";
        }
        $scores = $owned['pointIds'] === [] ? 0 : DB::table('judging_scores')->whereIn('point_id', $owned['pointIds'])->count();
        $requests = DB::table('judging_change_requests')->whereIn('lane_id', $owned['laneIds'])->count();
        if ($scores > 0 || $requests > 0) {
            $refusals[] = "Run {$runId} has been judged: ".implode(' and ', array_filter([
                $scores > 0 ? "{$scores} judge ".($scores === 1 ? 'score' : 'scores') : null,
                $requests > 0 ? "{$requests} tester change ".($requests === 1 ? 'request' : 'requests') : null,
            ])).'. The judging record is append-only, so this run\'s evidence is kept.';
        }
        if ($owned['pointIds'] !== []) {
            foreach (DB::table('judging_calibrations')->get(['id', 'point_ids']) as $calibration) {
                $cited = array_map('intval', (array) (json_decode((string) $calibration->point_ids, true) ?: []));
                if (array_intersect($cited, $owned['pointIds']) !== []) {
                    $refusals[] = "Run {$runId}'s scoring point is measured by judging calibration #{$calibration->id}. It is kept.";
                }
            }
        }

        return $refusals;
    }

    /**
     * Every certificate in the lab's certificate clone that cites the run, as
     * "<package> <version> (<path>)". Only `tests` and `known_red` entries
     * name runs; an exemption carries neither, so it never matches (and is
     * never read as an exemption here: ExemptionScopeTest).
     *
     * @return list<string>
     */
    private function certificatesCiting(int $runId): array
    {
        $dir = rtrim((string) config('lab.certify.path'), '/\\');
        $out = [];
        foreach (glob($dir.'/*/*.json') ?: [] as $file) {
            $signed = json_decode((string) file_get_contents($file), true);
            if (! is_array($signed)) {
                continue;
            }
            $cited = [];
            foreach (['tests', 'known_red'] as $key) {
                foreach ((array) ($signed[$key] ?? []) as $entry) {
                    if (is_array($entry) && isset($entry['run_id'])) {
                        $cited[] = (int) $entry['run_id'];
                    }
                }
            }
            if (in_array($runId, $cited, true)) {
                $package = (string) ($signed['package'] ?? basename(dirname($file)));
                $version = (string) ($signed['version'] ?? basename($file, '.json'));
                $out[] = "{$package} {$version} (".basename(dirname($file)).'/'.basename($file).')';
            }
        }

        return $out;
    }

    /**
     * Harness conversations scoped to the run: a lane's Charlotte session and
     * its subagents (`charlotte:<session>`, `charlotte:<session>::sub::…`), and
     * the lab's own site builder and reviewer (`sites-lab-<role>:<lane>:<hex>`,
     * SiteHarnessSessions).
     *
     * @param  list<string>  $sessions
     * @param  list<int>  $laneIds
     * @return list<int>
     */
    private function threads(array $sessions, array $laneIds): array
    {
        $ids = [];
        foreach ($sessions as $sid) {
            array_push($ids, ...DB::table('harness_threads')->where(fn ($q) => $q->where('scope', 'charlotte:'.$sid)
                ->orWhere('scope', 'like', 'charlotte:'.$sid.'::%'))->pluck('id')->all());
        }
        foreach ($laneIds as $lane) {
            foreach (DB::table('harness_threads')->where('scope', 'like', 'sites-lab-%:'.$lane.':%')->get(['id', 'scope']) as $thread) {
                if (preg_match('/\Asites-lab-[a-z]+:'.$lane.':[a-f0-9]+\z/', (string) $thread->scope) === 1) {
                    $ids[] = $thread->id;
                }
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** @return array{0:int, 1:int} files, bytes */
    private static function measure(string $path): array
    {
        if (is_file($path)) {
            return [1, (int) filesize($path)];
        }
        $files = 0;
        $bytes = 0;
        foreach (File::allFiles($path, true) as $file) {
            $files++;
            $bytes += (int) $file->getSize();
        }

        return [$files, $bytes];
    }
}
