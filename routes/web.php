<?php

use App\Http\Controllers\ArtifactController;
use App\Http\Controllers\ArtifactFileController;
use App\Http\Controllers\JudgingController;
use App\Http\Controllers\JudgingRecordsController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\LabRunController;
use App\Http\Controllers\LabTestController;
use App\Http\Controllers\OverseerController;
use App\Http\Controllers\OwnerPasskeysController;
use App\Http\Controllers\RecordsController;
use App\Http\Controllers\SiteCaptureController;
use App\Http\Controllers\SiteConfigController;
use App\Http\Controllers\SiteLiveController;
use App\Http\Controllers\SiteRsiController;
use App\Http\Controllers\SpendController;
use App\Http\Controllers\TestLaneController;
use App\Http\Middleware\ActAsTheLabOwner;
use Illuminate\Support\Facades\Route;

/*
| flabs is a testing platform: every test is a brief -- the spec of the test --
| and a test runs through its lanes. There is no other way to run anything.
|
| The lab has NO SIGN-IN (owner, 2026-11-07): "this is local only. we don't need
| user auth at all. assume all web interaction is the user (me)". Every route in
| this group acts as the owner -- the first email in COUNCIL_OWNERS -- through
| ActAsTheLabOwner, so an approval still records who approved.
|
| What stays is the AGENT rule: request approval, approve, run and queue are
| ROUTES ONLY. The Overseer has no tool behind any of them, because an agent
| that can approve or launch its own draft makes the gate decorative.
|
| ONE exception, by the owner's ruling of 2026-11-15 (ForceTheQuestion
| q_0c6611d8: "agents may approve zero-paid tests"): an
| agent may approve a test none of whose lanes can make a paid call, with
| `lab:agent-approve` (LabTests::approveAsAgent). It records the agent and the
| ruling in lab_test_approvals and the test page marks it agent-approved. A test
| with any lane that can spend stays a person's to approve, here; a lane change
| that makes an agent-approved test paid sends it back to awaiting approval.
|
| Voting routes are retired. Owner passkey management and its audit remain.
*/
Route::middleware(ActAsTheLabOwner::class)->group(function (): void {
    // The two labs. `flabs.gen` opens on the flow lab rather than a welcome page.
    Route::get('/', [LabController::class, 'index'])->name('home');
    Route::get('/docs', [LabController::class, 'documents'])->name('docs');
    Route::get('/sites', [LabController::class, 'sites'])->name('sites');
    Route::get('/sites/{laneId}/live', [SiteLiveController::class, 'show'])->whereNumber('laneId')->name('sites.live');
    Route::get('/lab/sites/{laneId}/live', [SiteLiveController::class, 'state'])->whereNumber('laneId')->name('sites.live.state');
    Route::post('/lab/sites/{laneId}/live/ops', [SiteLiveController::class, 'apply'])->whereNumber('laneId')->name('sites.live.ops');
    Route::post('/lab/sites/{laneId}/live/auth', [SiteLiveController::class, 'authorize'])->whereNumber('laneId')->name('sites.live.auth');
    Route::get('/sites/rsi/{id}', [SiteRsiController::class, 'show'])->whereUuid('id')->name('sites.rsi');
    Route::get('/lab/sites/rsi/{id}', [SiteRsiController::class, 'state'])->whereUuid('id')->name('sites.rsi.state');
    Route::post('/lab/sites/rsi/{id}/stop', [SiteRsiController::class, 'stop'])->whereUuid('id')->name('sites.rsi.stop');
    // Saved sites (App\Lab\Sites\SiteConfigs): the list, the lab's viewer, and
    // the site itself as a visitor gets it, page by page.
    Route::get('/sites/saved', [SiteConfigController::class, 'index'])->name('sites.saved');
    Route::get('/sites/saved/{laneId}', [SiteConfigController::class, 'show'])->whereNumber('laneId')->name('sites.saved.show');
    Route::get('/sites/saved/{laneId}/view/{path?}', [SiteConfigController::class, 'view'])->whereNumber('laneId')
        ->where('path', '[A-Za-z0-9/_.~-]*')->name('sites.saved.view');
    Route::get('/lab/sites/{laneId}/captures/{width}', [SiteCaptureController::class, 'show'])
        ->whereNumber('laneId')->where('width', '375|768|1280')->name('sites.capture');

    // Human control over findings. A channel full of noise stops being read
    // exactly when the next real finding arrives, so someone has to be able to
    // say "not this one" -- and to take it back.
    Route::post('/lab/learnings/{id}/annotate', [LabController::class, 'annotateLearning'])->name('lab.annotate');
    Route::post('/lab/learnings/{id}/dismiss', [LabController::class, 'dismissLearning'])->name('lab.dismiss');
    Route::post('/lab/learnings/{id}/review', [LabController::class, 'reviewLearning'])->name('lab.review');
    Route::post('/lab/learnings/{id}/restore', [LabController::class, 'restoreLearning'])->name('lab.restore');

    // A test: its page, drafting one from a sentence, and the gate.
    Route::get('/tests/{id}', [LabTestController::class, 'show'])->whereNumber('id')->name('tests.show');
    Route::post('/lab/tests/draft', [LabTestController::class, 'draft'])
        ->middleware('throttle:6,1')->name('tests.draft');
    Route::post('/lab/tests/{id}/request-approval', [LabTestController::class, 'requestApproval'])->whereNumber('id')->name('tests.request-approval');
    Route::post('/lab/tests/{id}/approve', [LabTestController::class, 'approve'])->whereNumber('id')->name('tests.approve');
    Route::delete('/lab/tests/{id}', [LabTestController::class, 'destroy'])->whereNumber('id')->name('tests.destroy');
    Route::post('/lab/tests/{id}/supersede', [LabTestController::class, 'supersede'])->whereNumber('id')->name('tests.supersede');

    /*
    | A test's lanes, configured by a person at any status: which runtime, and
    | which builder -- a model, or a control.
    */
    Route::post('/lab/tests/{testId}/lanes', [TestLaneController::class, 'store'])->whereNumber('testId')->name('lanes.store');
    Route::patch('/lab/test-lanes/{laneId}', [TestLaneController::class, 'update'])->whereNumber('laneId')->name('lanes.update');
    Route::delete('/lab/test-lanes/{laneId}', [TestLaneController::class, 'destroy'])->whereNumber('laneId')->name('lanes.destroy');
    Route::post('/lab/test-lanes/{laneId}/move', [TestLaneController::class, 'move'])->whereNumber('laneId')->name('lanes.move');

    /*
    | Running: one lane now, or a queue of lanes one after another. Both refuse
    | an unapproved test before anything is created.
    */
    Route::post('/lab/test-lanes/{laneId}/run', [LabRunController::class, 'runLane'])->whereNumber('laneId')->name('lanes.run');
    Route::post('/lab/tests/{testId}/queue', [LabRunController::class, 'queue'])->whereNumber('testId')->name('tests.queue');
    Route::post('/lab/runs/{id}/cancel', [LabRunController::class, 'cancel'])->whereNumber('id')->name('runs.cancel');
    // One stuck lane, audited; the twin of `lab:lane-cancel`. Deletes nothing.
    Route::post('/lab/lanes/{id}/cancel', [LabRunController::class, 'cancelLane'])->whereNumber('id')->name('lab.lanes.cancel');
    Route::post('/lab/lanes/{id}/report', [LabRunController::class, 'report'])->name('lab.lanes.report');
    // Deleting a run and every file it wrote; the twin of `lab:run-delete` (App\Lab\Lanes\RunDeletion).
    Route::get('/lab/runs/{id}/deletion', [LabRunController::class, 'deletionPlan'])->whereNumber('id')->name('runs.deletion');
    Route::delete('/lab/runs/{id}', [LabRunController::class, 'destroy'])->whereNumber('id')->name('runs.destroy');

    /*
    | Website-quality judging for one lane (app/Lab/Judging): the three scoring
    | points side by side, and a tester's change requests. Scoring itself is a
    | command, where a paid pass needs the owner's approval; no route spends.
    */
    Route::get('/judging', [JudgingController::class, 'index'])->name('judging');
    Route::get('/judging/lanes/{laneId}', [JudgingController::class, 'show'])->whereNumber('laneId')->name('judging.lane');
    Route::get('/lab/judging/lanes/{laneId}', [JudgingController::class, 'state'])->whereNumber('laneId')->name('judging.lane.state');
    Route::post('/lab/judging/lanes/{laneId}/change-requests', [JudgingController::class, 'changeRequest'])->whereNumber('laneId')->name('judging.change-requests');

    /*
    | Spend (App\Lab\Spend): every paid model call, the budgets that cap them and
    | the alert levels on them. The same changes `lab:budget` and `lab:alert`
    | make; no route here spends money.
    */
    Route::get('/spend', [SpendController::class, 'index'])->name('spend');
    Route::get('/lab/spend', [SpendController::class, 'state'])->name('spend.state');
    Route::post('/lab/spend/budgets', [SpendController::class, 'storeBudget'])->name('spend.budgets.store');
    Route::post('/lab/spend/budgets/{id}/cap', [SpendController::class, 'capBudget'])->whereNumber('id')->name('spend.budgets.cap');
    Route::post('/lab/spend/budgets/{id}/archive', [SpendController::class, 'archiveBudget'])->whereNumber('id')->name('spend.budgets.archive');
    Route::post('/lab/spend/alerts', [SpendController::class, 'storeAlert'])->name('spend.alerts.store');
    Route::delete('/lab/spend/alerts/{id}', [SpendController::class, 'destroyAlert'])->whereNumber('id')->name('spend.alerts.destroy');
    Route::post('/lab/spend/firings/{id}/acknowledge', [SpendController::class, 'acknowledge'])->whereNumber('id')->name('spend.firings.acknowledge');

    /*
    | Records: everything the CLI did, readable from the lab (owner, 2026-11-12:
    | "the ui needs to be in sync with whatever you do via cli"). GETs only;
    | App\Lab\Records\CliSurfaces maps every command to one of these, and
    | CliSurfacesTest fails when a command or an artifact type has none.
    */
    Route::get('/records', [RecordsController::class, 'index'])->name('records');
    Route::get('/records/certificates', [RecordsController::class, 'certificates'])->name('records.certificates');
    Route::get('/records/deletions', [RecordsController::class, 'deletions'])->name('records.deletions');
    Route::get('/records/storage', [RecordsController::class, 'storage'])->name('records.storage');
    Route::get('/records/kit-host', [RecordsController::class, 'kitHost'])->name('records.kit-host');
    Route::get('/records/kit-host/{key}/build-log', [RecordsController::class, 'buildLog'])->where('key', '(?:[0-9a-f]{12}|[0-9a-f]{24})(\.building)?')->name('records.kit-host.build-log');
    Route::get('/records/kit-host/{key}/adapter-build-log', [RecordsController::class, 'adapterBuildLog'])->where('key', '[0-9a-f]{24}')->name('records.kit-host.adapter-build-log');

    // The owner's passkeys and the step-up trail (App\Lab\Owner). Enrolment
    // and revocation go through the same step-up gate as council owner actions.
    Route::get('/owner/passkeys', [OwnerPasskeysController::class, 'show'])->name('owner.passkeys');
    Route::post('/owner/passkeys/register/options', [OwnerPasskeysController::class, 'registerOptions'])->name('owner.passkeys.register-options');
    Route::post('/owner/passkeys/register', [OwnerPasskeysController::class, 'register'])->name('owner.passkeys.register');
    Route::post('/owner/passkeys/{id}/revoke', [OwnerPasskeysController::class, 'revoke'])->where('id', '[A-Za-z0-9_-]{1,1024}')->name('owner.passkeys.revoke');
    Route::get('/sites/findings', [RecordsController::class, 'findings'])->name('sites.findings');
    Route::get('/judging/points', [JudgingRecordsController::class, 'points'])->name('judging.points');
    Route::get('/judging/points/{id}', [JudgingRecordsController::class, 'point'])->whereNumber('id')->name('judging.point');
    Route::get('/judging/scores/{id}', [JudgingRecordsController::class, 'score'])->whereNumber('id')->name('judging.score');
    Route::get('/lab/judging/scores/{id}', [JudgingRecordsController::class, 'scoreJson'])->whereNumber('id')->name('judging.score.state');
    Route::get('/judging/catalog', [JudgingRecordsController::class, 'catalog'])->name('judging.catalog');
    Route::get('/lab/judging/points/{id}/file', [ArtifactFileController::class, 'pointFile'])->whereNumber('id')->name('judging.point.file');
    Route::get('/lab/lanes/{id}/artifacts', [ArtifactFileController::class, 'kitLane'])->whereNumber('id')->name('lanes.artifacts');
    Route::get('/lab/lanes/{id}/artifacts/file', [ArtifactFileController::class, 'kitLaneFile'])->whereNumber('id')->name('lanes.artifacts.file');

    Route::get('/runs/{id}', [LabRunController::class, 'show'])->whereNumber('id')->name('runs.show');
    Route::get('/lab/runs/{id}/lanes', [LabRunController::class, 'lanes'])->whereNumber('id')->name('runs.lanes');
    Route::get('/lab/lanes/{id}/activity', [LabRunController::class, 'activity'])->whereNumber('id')->name('lanes.activity');

    // A document a lane wrote.
    Route::get('/lab/docs/artifact/{run}/{name}', [ArtifactController::class, 'show'])->name('lab.docs.artifact');
    // ...and the same document as the reviewer saw it, and part by part.
    Route::get('/lab/docs/artifact/{run}/{name}/rendered', [ArtifactController::class, 'rendered'])->name('lab.docs.artifact.rendered');
    Route::get('/lab/docs/artifact/{run}/{name}/parts', [ArtifactController::class, 'parts'])->name('lab.docs.artifact.parts');
    Route::get('/lab/docs/artifact/{run}/{name}/part', [ArtifactController::class, 'part'])->name('lab.docs.artifact.part');

    /*
    | The Overseer's conversation. It has no page and no store: its tools write
    | tests into the labs. The conversation itself is fancy-chat-php's, under
    | /lab/chat (LabChatServiceProvider); these are the lab's own pieces of it.
    */
    Route::get('/lab/overseer/session', [OverseerController::class, 'session'])->name('lab.overseer.session');
    Route::post('/lab/overseer/references', [OverseerController::class, 'references'])->name('lab.overseer.references');
    Route::get('/lab/overseer/tool-output/{thread}/{toolCall}', [OverseerController::class, 'toolOutput'])->name('lab.overseer.tool-output');
    Route::post('/lab/overseer/new-conversation', [OverseerController::class, 'newConversation'])->name('lab.overseer.new');
    Route::get('/lab/overseer/reference/{id}/image', [OverseerController::class, 'referenceImage'])->name('lab.overseer.reference.image');
});

// The Overseer had a page of its own; its tests live in the labs. An old link
// lands on the documents lab rather than on a 404.
Route::redirect('/overseer', '/docs', 301);
