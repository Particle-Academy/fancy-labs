<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Navigation\LabMenu;
use App\Lab\Tests\FlowKinds;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestDraft;
use App\Lab\Tests\TestNotDeletable;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A test's page, its drafting, and the gate.
 *
 * ## The gate is a person's
 *
 * draft → awaiting approval → approved. Request-approval and approve are routes
 * only, reachable by a person on this page, which shows the frozen spec and the
 * reference images exactly as they will run. The Overseer has no tool for
 * either: an agent that can approve its own draft makes the gate decorative.
 *
 * ## Lanes are not behind the gate
 *
 * A test's lanes -- which runtime, which model or control -- are edited and run
 * from this page at any status; only RUNNING requires approval. See
 * {@see TestLaneController} and {@see LabRunController}.
 */
final class LabTestController extends Controller
{
    public function show(int $id): InertiaResponse|Response
    {
        try {
            $test = (new LabTests)->find($id);
        } catch (RuntimeException) {
            abort(404, 'No such test.');
        }

        // The menu marks the lab this test belongs to (App\Lab\Navigation\LabMenu).
        request()->attributes->set(LabMenu::LAB_ATTRIBUTE, (string) ($test['lab'] ?? ''));

        return Inertia::render('LabTest', (new TestPresenter)->page($test));
    }

    /**
     * Draft a test from a sentence, in either lab. It lands as a DRAFT written
     * by a person, in the same table the Overseer's tests go to, through the
     * same gate.
     */
    public function draft(Request $request): JsonResponse
    {
        $lab = (string) $request->input('lab', TestSpec::LAB_FLOW);
        $kinds = FlowKinds::bare();

        $result = (new TestDraft)->fromDescription($lab, (string) $request->input('description', ''), $kinds);

        if (! $result['ok']) {
            return response()->json($result, 422);
        }

        $errors = $result['spec']->errors($kinds);

        if ($errors !== []) {
            return response()->json(['ok' => false, 'message' => implode(' ', $errors)], 422);
        }

        $test = (new LabTests)->draft($result['spec'], 'operator');

        return response()->json(['ok' => true, 'test' => TestPresenter::spec($test), 'url' => $test['url']]);
    }

    public function requestApproval(int $id): JsonResponse
    {
        return $this->step(fn (LabTests $tests): array => $tests->requestApproval($id));
    }

    /**
     * Every lab request acts as the owner (ActAsTheLabOwner); record them. With
     * no owner configured there is nobody to record, and an approval naming
     * nobody reads exactly like one from before approvers existed -- so refuse.
     */
    public function approve(int $id, Request $request): JsonResponse
    {
        $approver = $request->user()?->getAuthIdentifier();

        if ($approver === null) {
            return response()->json(['error' => 'No lab owner is configured: set COUNCIL_OWNERS to the owner\'s email.'], 503);
        }

        return $this->step(fn (LabTests $tests): array => $tests->approve($id, (int) $approver));
    }

    /** Delete a test, every revision it superseded, its lanes, and every run it produced. */
    /** The twin of `lab:supersede`: the same LabTests::supersedeBy, audited with a ui actor. */
    public function supersede(int $id, Request $request): JsonResponse
    {
        $by = $request->input('by');
        if (! is_numeric($by) || (int) $by < 1) {
            return response()->json(['error' => 'Name the approved test that replaces this one, by id.'], 422);
        }
        try {
            $result = (new LabTests)->supersedeBy($id, (int) $by, (string) $request->input('reason', ''), 'ui'.($request->user()?->email ? ':'.$request->user()->email : ''));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['test' => TestPresenter::spec($result['from']), 'by' => TestPresenter::spec($result['to'])]);
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $test = (new LabTests)->find($id);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        try {
            $removed = (new LabTests)->delete($id, 'ui', request()->user()?->email);
        } catch (TestNotDeletable $e) {
            // The twin of `lab:test-delete`: nothing was removed, every reason listed.
            return response()->json(['error' => 'This test cannot be deleted: one or more of its runs must be kept.', 'refusals' => $e->reasons], 409);
        }

        return response()->json($removed + [
            'deleted' => true,
            'lab' => $test['lab'],
            'redirect' => match ($test['lab']) {
                TestSpec::LAB_DOCUMENTS => '/docs', TestSpec::LAB_SITES => '/sites', default => '/'
            },
        ]);
    }

    private function step(callable $move): JsonResponse
    {
        try {
            return response()->json(['test' => TestPresenter::spec($move(new LabTests))]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}
