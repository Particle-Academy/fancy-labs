<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\HiddenIslands;
use App\Lab\KitSite\KitCatalogue;
use App\Lab\KitSite\KitSiteVerdict;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Four false positives that blocked test-81 (every-component-kit-v1), fixed
 * without letting the checks pass vacuously:
 *
 *  1. keyboard.focus read only the focused element's own styles. A ring on a
 *     near ancestor (ColorPicker swatch, Pillbox wrapper) or a direct child row
 *     (FileBrowser treeitem) now counts, but only when it appears with focus
 *     and is gone without it, measured after CSS transitions finish.
 *  2. render.island "has no box" for islands invisible on purpose: a SkipLink
 *     (which must show a box and a focus ring when focused) and a builtin
 *     Captcha (which must render only hidden fields), declared per island in
 *     resources/kit-site/hidden-islands.json.
 *  3. The Tab walk's limit counts the inner stops of native date and media
 *     controls, and a walk that runs out is "exhausted", not "unreached".
 *
 * The browser half runs tests/browser/kit-inspector-focus.mjs: every must-pass
 * case beside a must-still-fail twin, on the same probe code the inspector runs.
 */
final class KitInspectorFocusTest extends TestCase
{
    public function test_the_focus_hidden_island_and_walk_probes_pass_their_cases_and_fail_their_twins_in_a_browser(): void
    {
        $playwright = base_path('vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs');
        if (! is_file($playwright)) {
            $this->markTestSkipped("No Playwright at {$playwright}: the browser half of this test cannot run here.");
        }
        $process = new Process([(string) config('lab.lanes.node', 'node'), base_path('tests/browser/kit-inspector-focus.mjs')], base_path(), null, null, 180);
        $process->run();
        $out = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $out);
        // A run that checked nothing proves nothing: every case reported.
        $this->assertSame(20, preg_match_all('/^ok   /m', $out), $out);
        $this->assertSame(9, preg_match_all('/^ok   .*TWIN/m', $out), 'every must-pass case keeps its must-still-fail twin');
    }

    public function test_hidden_islands_are_declared_per_catalogue_type_with_a_rule_and_a_reason(): void
    {
        $declared = HiddenIslands::all();

        $this->assertSame(['react-fancy:SkipLink', 'fancy-captcha-ui:Captcha'], array_keys($declared));
        $this->assertSame([], array_diff(array_keys($declared), KitCatalogue::types()), 'a declaration for an island the catalogue does not have');
        $this->assertSame('visible-on-focus', $declared['react-fancy:SkipLink']['rule']);
        $this->assertSame('hidden-fields-only', $declared['fancy-captcha-ui:Captcha']['rule']);
        $this->assertSame([['attribute' => 'data-fancy-captcha-mode', 'values' => ['builtin']]], $declared['fancy-captcha-ui:Captcha']['requires']);
    }

    public function test_the_inspector_jobs_carry_the_declarations(): void
    {
        foreach (['app/Lab/KitSite/KitSiteRunner.php', 'app/Lab/Judging/Artifacts/KitSiteCollector.php'] as $file) {
            $this->assertStringContainsString("'hiddenIslands' => HiddenIslands::all()", (string) file_get_contents(base_path($file)), $file);
        }
        $this->assertStringContainsString('job.hiddenIslands', (string) file_get_contents(base_path('lanes/node/kit-site/inspect.mjs')));
    }

    /** @param array<string,mixed> $checks */
    private function failures(array $checks): array
    {
        return KitSiteVerdict::failures(['pages' => [['route' => '/x', 'width' => 1280, 'checks' => ['ssr' => ['status' => 200]] + $checks]]]);
    }

    public function test_an_exhausted_walk_is_reported_as_exhausted_not_as_unreached(): void
    {
        $failures = $this->failures(['keyboard' => ['tabbable' => 10, 'reached' => 4, 'unreached' => ['button a', 'button b'], 'exhausted' => true, 'limit' => 44, 'trapped' => false, 'outOfOrder' => 0, 'focusInvisible' => []]]);

        $this->assertSame(['keyboard.walk'], array_column($failures, 'check'));
        $this->assertStringContainsString('all 44 steps', $failures[0]['detail']);
        $this->assertStringContainsString('2 of 10 not reached by then', $failures[0]['detail']);

        // Everything reached, then the walk ran out: evidence, not a failure,
        // exactly as the trap check never failed a walk that reached it all.
        $allReached = $this->failures(['keyboard' => ['tabbable' => 10, 'reached' => 10, 'unreached' => [], 'exhausted' => true, 'limit' => 44, 'trapped' => false, 'outOfOrder' => 0, 'focusInvisible' => []]]);
        $this->assertSame([], $allReached);

        $escaped = $this->failures(['keyboard' => ['tabbable' => 10, 'reached' => 8, 'unreached' => ['button a'], 'exhausted' => false, 'limit' => 44, 'trapped' => false, 'outOfOrder' => 0, 'focusInvisible' => []]]);
        $this->assertSame(['keyboard'], array_column($escaped, 'check'));
        $this->assertStringContainsString('never reached by Tab', $escaped[0]['detail']);
    }

    public function test_a_declared_hidden_island_fails_only_when_it_does_not_prove_its_rule(): void
    {
        $proved = $this->failures(['render' => ['emptyIslands' => [], 'hiddenIslands' => [
            ['type' => 'react-fancy:SkipLink', 'rule' => 'visible-on-focus', 'ok' => true, 'detail' => 'focused, it has a box and a focus ring (self)'],
        ]]]);
        $this->assertSame([], $proved);

        $unproved = $this->failures(['render' => ['emptyIslands' => ['react-fancy:Card'], 'hiddenIslands' => [
            ['type' => 'react-fancy:SkipLink', 'rule' => 'visible-on-focus', 'ok' => false, 'detail' => 'gets no box even when focused'],
        ]]]);
        $this->assertSame(['render.island', 'render.island'], array_column($unproved, 'check'));
        $this->assertSame('react-fancy:Card has no box', $unproved[0]['detail']);
        $this->assertStringContainsString('react-fancy:SkipLink has no box, and as a declared visible-on-focus island it gets no box even when focused', $unproved[1]['detail']);
    }
}
