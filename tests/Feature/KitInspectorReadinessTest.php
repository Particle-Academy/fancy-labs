<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitSiteVerdict;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class KitInspectorReadinessTest extends TestCase
{
    public function test_declared_but_missing_islands_fail_the_structural_verdict(): void
    {
        $failures = KitSiteVerdict::failures(['pages' => [['route' => '/fixture', 'width' => 1280, 'checks' => [
            'ssr' => ['status' => 200], 'render' => ['missingIslands' => ['fixture:Panel']],
        ]]]]);
        $this->assertSame([['check' => 'render.island', 'page' => '/fixture', 'width' => 1280, 'detail' => 'fixture:Panel is not on the page']], $failures);
    }

    public function test_late_and_never_drawn_islands_have_bounded_browser_evidence(): void
    {
        $playwright = (string) config('lab.kit_site.playwright');
        if (! is_file($playwright)) {
            $this->markTestSkipped('The configured hosted Playwright module is unavailable.');
        }
        $output = sys_get_temp_dir().'/inspector-readiness-'.bin2hex(random_bytes(8));
        try {
            $process = new Process([(string) config('lab.lanes.node'), base_path('tests/browser/kit-inspector-readiness.mjs'), $playwright, $output], base_path(), null, null, 90);
            $process->run();
            $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $proof = json_decode(File::get($output.'/proof.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(6, $proof['checks']);
            $this->assertSame([], $proof['failures']);
        } finally {
            File::deleteDirectory($output);
        }
    }
}
