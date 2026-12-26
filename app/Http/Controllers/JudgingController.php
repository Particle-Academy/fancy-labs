<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Judging\JudgingPresenter;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\LabOwners;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

/**
 * The judging page for one lane and its API. Viewing never launches judging,
 * paid or not: scoring is a command (judging:score / judging:round), where an
 * owner approval can be required. Submitting a change request is a route,
 * because the tester may be a person on this page.
 */
final class JudgingController extends Controller
{
    /** Every calibration (metrics, selection, spend against its cap) and the latest scoring points. */
    public function index(JudgingPresenter $presenter): Response
    {
        return Inertia::render('JudgingIndex', $presenter->index());
    }

    public function show(int $laneId, JudgingPresenter $presenter): Response
    {
        try {
            return Inertia::render('Judging', $presenter->lane($laneId));
        } catch (RuntimeException) {
            abort(404);
        }
    }

    public function state(int $laneId, JudgingPresenter $presenter): JsonResponse
    {
        try {
            return response()->json($presenter->lane($laneId));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    public function changeRequest(int $laneId, Request $request, ChangeRequests $requests): JsonResponse
    {
        $data = $request->validate([
            'round' => ['required', 'integer', 'min:1', 'max:'.(int) config('judging.rounds.max', 2)],
            'tester_kind' => ['required', 'in:human,agent'],
            'tester' => ['nullable', 'string', 'max:191'],
            'text' => ['required', 'string', 'max:20000'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
        ]);
        // A person on this page is the lab owner (ActAsTheLabOwner); an agent names itself.
        $tester = $data['tester_kind'] === 'human' ? ($request->user()?->email ?? LabOwners::owner()?->email ?? 'owner') : (string) ($data['tester'] ?? '');
        // Verbatim: read the text from the raw JSON body, because the global
        // TrimStrings middleware has already trimmed $request->input('text').
        $raw = json_decode((string) $request->getContent(), true);
        $text = is_array($raw) && is_string($raw['text'] ?? null) ? $raw['text'] : (string) $data['text'];
        try {
            $cr = $requests->submit($laneId, (int) $data['round'], $data['tester_kind'], $tester, $text, $data['items']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['change_request' => $cr], 201);
    }
}
