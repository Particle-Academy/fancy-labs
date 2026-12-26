<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Spend\LabBudgets;
use App\Lab\Spend\SpendAlerts;
use App\Lab\Spend\SpendTracker;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The Spend page: every paid model call the lab made, the budgets that cap
 * them, and the alert levels on those budgets. The same changes `lab:budget`
 * and `lab:alert` make, with the person recorded as who made them.
 */
final class SpendController extends Controller
{
    public function index(SpendTracker $tracker): Response
    {
        return Inertia::render('Spend', ['spend' => $tracker->present()]);
    }

    public function state(SpendTracker $tracker): JsonResponse
    {
        return response()->json(['spend' => $tracker->present()]);
    }

    public function storeBudget(Request $request, LabBudgets $budgets): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:96'], 'cap_usd' => ['required', 'numeric', 'gt:0'],
            'period' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:500'], 'approval' => ['nullable', 'string', 'max:96'],
            'labs' => ['array'], 'kinds' => ['array'], 'purposes' => ['array'], 'models' => ['array'],
        ]);

        return $this->attempt(fn () => $budgets->add($data['name'], (float) $data['cap_usd'], $data['period'], [
            'labs' => $data['labs'] ?? [], 'kinds' => $data['kinds'] ?? [], 'purposes' => $data['purposes'] ?? [], 'models' => $data['models'] ?? [],
        ], $this->actor($request), 'ui', $data['approval'] ?? null, $data['note'] ?? null));
    }

    public function capBudget(Request $request, int $id, LabBudgets $budgets): RedirectResponse
    {
        $data = $request->validate(['cap_usd' => ['required', 'numeric', 'gt:0']]);

        return $this->attempt(fn () => $budgets->setCap($id, (float) $data['cap_usd'], $this->actor($request), 'ui'));
    }

    public function archiveBudget(Request $request, int $id, LabBudgets $budgets): RedirectResponse
    {
        return $this->attempt(fn () => $budgets->archive($id, $this->actor($request), 'ui'));
    }

    public function storeAlert(Request $request, SpendAlerts $alerts): RedirectResponse
    {
        $data = $request->validate([
            'budget_id' => ['nullable', 'integer'], 'mode' => ['required', 'string'], 'threshold' => ['required', 'numeric', 'gt:0'],
            'period' => ['nullable', 'string'], 'note' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $alerts->add($data['budget_id'] ?? null, $data['mode'], (float) $data['threshold'], $this->actor($request), 'ui',
            ($data['budget_id'] ?? null) === null ? ($data['period'] ?? 'monthly') : null, $data['note'] ?? null));
    }

    public function destroyAlert(Request $request, int $id, SpendAlerts $alerts): RedirectResponse
    {
        return $this->attempt(fn () => $alerts->remove($id, $this->actor($request), 'ui'));
    }

    public function acknowledge(Request $request, int $id, SpendAlerts $alerts): RedirectResponse
    {
        return $this->attempt(fn () => $alerts->acknowledge($id, $this->actor($request)));
    }

    /** Every request acts as the lab owner (ActAsTheLabOwner); record who that is. */
    private function actor(Request $request): string
    {
        return (string) ($request->user()?->email ?? 'owner');
    }

    private function attempt(Closure $change): RedirectResponse
    {
        try {
            $change();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['spend' => $e->getMessage()]);
        }

        return redirect()->route('spend');
    }
}
