<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Coverage;
use App\Lab\Docs\DocTools;
use App\Lab\FlowTools;
use App\Lab\LearningStore;
use App\Lab\ReviewInbox;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\SiteRsi;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use FancyCms\Document\Reducer;
use FancyCms\PageSession;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\KindId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Support\SidecarToken;

/**
 * The two labs' pages: each lab's tests, and nothing that runs from here.
 *
 * ## A lab page lists tests
 *
 * Every test the lab has -- the ones flabs ships with, the ones a person
 * drafted, the ones the Overseer drafted -- in ONE list with its status, its
 * lanes and how each lane last ran. It used to show hardcoded scenarios with a
 * run button beside a separate list of tests that could only be linked to, so
 * the same instrument had two presentations and two ways to run. A test runs
 * from its own page, where its lanes are.
 *
 * ## A page load reads state
 *
 * It does not probe, spawn or call out. `FlowTools::resolve()` once ran here and
 * made the app call its own MCP server through a single PHP worker: every page
 * load deadlocked for the full timeout. What the tool path was when a run last
 * LOOKED is read from cache.
 */
final class LabController extends Controller
{
    public function index(): Response
    {
        return $this->lab(TestSpec::LAB_FLOW, [
            // Null until a run has observed it: "not yet checked" is not
            // "checked, and it was the fallback".
            'toolPath' => FlowTools::cached(),
            'kinds' => $this->kindSummary(),
            'learnings' => (new LearningStore)->all(),
        ]);
    }

    public function documents(): Response
    {
        return $this->lab(TestSpec::LAB_DOCUMENTS, [
            'writers' => array_map(static fn (string $kind): array => [
                'kind' => $kind,
                'package' => DocTools::packageFor($kind),
                'tests' => count(array_filter(
                    (new LabTests)->approved(TestSpec::LAB_DOCUMENTS),
                    static fn (array $t): bool => $t['kind'] === $kind,
                )),
            ], DocTools::KINDS),
        ]);
    }

    /**
     * The websites lab: the website-builder agent's tests (fancy-cms pages).
     *
     * `readiness` says plainly which parts of a run can work on this machine
     * today, so a lab that cannot yet judge a page never looks like one that
     * judged it and found nothing.
     */
    public function sites(): Response
    {
        return $this->lab(TestSpec::LAB_SITES, [
            'rsiSessions' => SiteRsi::recent(),
            'readiness' => [
                ['label' => 'Page reducer (fancy-cms)', 'ok' => class_exists(Reducer::class)],
                ['label' => 'Builder agent tools (fancy-cms agent surface)', 'ok' => class_exists(PageSession::class)],
                ['label' => 'Capture configuration (prism-browser)', 'ok' => $this->captureConfigured()],
                ['label' => 'Budgeted provider calls', 'ok' => HarnessSiteModels::ready()],
                ['label' => 'Structural checks and scoring', 'ok' => true],
            ],
        ]);
    }

    private function captureConfigured(): bool
    {
        $token = config('prism-browser.sidecar.token');
        if (! class_exists(PageCapture::class) || ! is_string($token)) {
            return false;
        }
        try {
            if (strlen(SidecarToken::forHeader($token)) < 32) {
                return false;
            }
            $origin = trim((string) config('prism-browser.capture.origins'));
            if ($origin !== rtrim((string) config('app.url'), '/')) {
                return false;
            }

            return CaptureOrigins::parse($origin)
                ->declares(rtrim((string) config('app.url'), '/').'/sites/1/render');
        } catch (BrowserRefused) {
            return false;
        }
    }

    /** Record a human's note on a finding. */
    public function annotateLearning(string $id, Request $request): JsonResponse
    {
        $ok = (new LearningStore)->annotate($id, (string) $request->input('note'));

        return response()->json(['ok' => $ok, 'learnings' => (new LearningStore)->all()], $ok ? 200 : 422);
    }

    /**
     * Dismiss a finding, with a reason.
     *
     * The reason is required -- a dismissal nobody explained is, six months
     * later, indistinguishable from one nobody thought about.
     */
    public function dismissLearning(string $id, Request $request): JsonResponse
    {
        $store = new LearningStore;
        $ok = $store->dismiss($id, (string) $request->input('reason'));

        return response()->json(['ok' => $ok, 'learnings' => $store->all()], $ok ? 200 : 422);
    }

    /** Undo a dismissal -- a judgement can be wrong in both directions. */
    public function restoreLearning(string $id): JsonResponse
    {
        $store = new LearningStore;
        $ok = $store->restore($id);

        return response()->json(['ok' => $ok, 'learnings' => $store->all()], $ok ? 200 : 422);
    }

    /**
     * Push a finding to a reviewing agent, and say honestly what happened.
     *
     * Three outcomes, all distinct and all reported: sent; marked on disk but
     * no inbox configured; marked on disk but the send failed. The middle one
     * looks like success from the outside and delivers nothing.
     */
    public function reviewLearning(string $id, Request $request): JsonResponse
    {
        $result = (new ReviewInbox)->send($id, $request->input('note'));

        return response()->json(
            $result + ['learnings' => (new LearningStore)->all()],
            $result['ok'] ? 200 : 422,
        );
    }

    /** @param array<string,mixed> $extra */
    private function lab(string $lab, array $extra): Response
    {
        $presenter = new TestPresenter;

        return Inertia::render('Lab', [
            'lab' => $lab,
            // Every current test, WHATEVER its status: a draft the Overseer just
            // wrote must be visible where it will run, or nobody reviews it.
            'tests' => array_map($presenter->summary(...), (new LabTests)->forLab($lab)),
        ] + $extra);
    }

    /**
     * Every kind the flow lab is responsible for, with the approved test that
     * covers it. From the LIVE registry, so a kind added by a package lands here
     * on its own rather than as a quietly smaller denominator.
     *
     * @return array<string,mixed>
     */
    private function kindSummary(): array
    {
        $committed = [];

        foreach ((new LabTests)->approved(TestSpec::LAB_FLOW) as $test) {
            foreach ($test['must_use_kinds'] as $kind) {
                $committed[$kind] ??= ['id' => $test['id'], 'title' => $test['title']];
            }
        }

        $rows = [];

        foreach (app(NodeKindRegistry::class)->all() as $kind) {
            $bare = KindId::bare($kind->name);

            $rows[] = [
                'name' => $bare,
                'category' => $kind->category,
                'label' => $kind->label,
                'isHostKind' => str_starts_with($bare, 'lab_'),
                'coverable' => ! array_key_exists($bare, Coverage::UNCOVERABLE),
                'uncoverableReason' => Coverage::UNCOVERABLE[$bare] ?? null,
                'committedBy' => $committed[$bare] ?? null,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

        return [
            'rows' => $rows,
            'total' => count(array_filter($rows, static fn (array $r): bool => $r['coverable'])),
            // Printed on the page, not only in the code. Excluding a kind is
            // defensible; excluding it invisibly is not.
            'uncoverable' => Coverage::UNCOVERABLE,
        ];
    }
}
