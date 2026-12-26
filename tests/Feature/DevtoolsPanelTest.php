<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Devtools\DevtoolsChecks;
use App\Lab\Lanes\LaneCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Synthetic checker controls, never substituted for native browser captures. */
final class DevtoolsPanelTest extends TestCase
{
    public function test_the_panel_has_a_zero_paid_candidate_route(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-devtools', 'repo' => 'fancy-devtools'],
            (new CandidateInstaller)->resolve('fancy-devtools'));
        $this->assertContains('devtools-panel-v1', LaneCatalog::ZERO_PAID_REFERENCES);
    }

    public function test_the_complete_browser_observations_pass(): void
    {
        $judged = DevtoolsChecks::evaluate(self::good(), 0);
        $this->assertSame([], $judged['failures']);
        $this->assertSame(DevtoolsChecks::STEPS, array_column($judged['steps'], 'call'));
        $this->assertNotContains(false, array_column($judged['steps'], 'pass'));
    }

    public static function defects(): array
    {
        return [
            'package mounted itself' => ['mounting', ['initial_panels'], 1],
            'launcher absent' => ['mounting', ['themes', 'light', 'launcher'], 0],
            'panel absent' => ['mounting', ['themes', 'dark', 'panels'], 0],
            'problem not shown' => ['problems', ['themes', 'light', 'problem_titles'], []],
            'acknowledgement ignored' => ['problems', ['themes', 'dark', 'acknowledged'], false],
            'activity lost' => ['activity', ['themes', 'light', 'activity_text'], ''],
            'adapter failure hid its peer' => ['adapters', ['themes', 'dark', 'adapters'], []],
            'query summary incorrect' => ['adapters', ['themes', 'light', 'query', 'summary', 'fetching'], 0],
            'timeline did not bound events' => ['adapters', ['themes', 'dark', 'timeline_events'], ['old', 'middle', 'last']],
            'unregister ignored' => ['adapters', ['themes', 'light', 'after_unregister'], ['good', 'broken', 'fancy-query', 'timeline']],
            'secret exported' => ['bridge-redaction', ['themes', 'dark', 'bridge'], ['apiKey' => 'lab-secret-canary']],
            'agent view differs' => ['bridge-redaction', ['themes', 'light', 'store_export'], ['not' => 'the same view']],
            'clear ignored' => ['bridge-redaction', ['themes', 'dark', 'after_clear', 'problems'], [['title' => 'still there']]],
            'browser error missed' => ['browser-diagnostics', ['themes', 'light', 'browser_titles'], []],
            'cleanup ignored' => ['browser-diagnostics', ['themes', 'dark', 'after_diagnostics_cleanup'], ['Lab browser event', 'Lab promise rejection', 'Lab after cleanup']],
            'render error fallback missing' => ['render-boundary', ['themes', 'light', 'fallback_text'], ''],
            'render error not recorded' => ['render-boundary', ['themes', 'dark', 'render_problems'], []],
            'light-host root tokens ignored' => ['theme-tokens', ['themes', 'light', 'palette', 'background'], 'rgb(9, 13, 18)'],
            'both labels drove the same host theme' => ['theme-tokens', ['themes', 'dark', 'host_background'], 'rgb(250, 250, 250)'],
            'dark-host root tokens ignored' => ['theme-tokens', ['themes', 'dark', 'palette', 'text'], 'rgb(231, 237, 244)'],
            'explicit override lost' => ['theme-tokens', ['themes', 'light', 'override_background'], 'rgb(9, 13, 18)'],
            'wrapper accidentally overrides root' => ['theme-tokens', ['themes', 'dark', 'wrapper_background'], 'rgb(255, 0, 0)'],
            'fallback colour changed' => ['theme-tokens', ['themes', 'dark', 'fallback_background'], 'rgb(0, 0, 0)'],
            'unexpected console failure' => ['browser-health', ['console_errors'], ['Unrelated application crash']],
            'external request' => ['browser-health', ['external_requests'], ['https://example.com/unexpected']],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_planted_observation_defect_fails(string $step, array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertContains($step, array_column(DevtoolsChecks::evaluate($capture, 0)['failures'], 'check'));
    }

    public function test_a_nonzero_driver_exit_or_missing_theme_never_passes(): void
    {
        $this->assertNotEmpty(DevtoolsChecks::evaluate(self::good(), 7)['failures']);
        $this->assertNotEmpty(DevtoolsChecks::evaluate([], 0)['failures']);
    }

    public static function good(): array
    {
        $themes = [];
        foreach (['light', 'dark'] as $theme) {
            $palette = $theme === 'light'
                ? ['background' => 'rgb(20, 30, 40)', 'text' => 'rgb(220, 230, 240)', 'border' => 'rgb(70, 80, 90)', 'muted' => 'rgb(160, 170, 180)', 'error' => 'rgb(255, 110, 130)']
                : ['background' => 'rgb(30, 40, 50)', 'text' => 'rgb(230, 240, 250)', 'border' => 'rgb(80, 90, 100)', 'muted' => 'rgb(170, 180, 190)', 'error' => 'rgb(255, 120, 140)'];
            $themes[$theme] = ['launcher' => 1, 'panels' => 1, 'host_background' => $theme === 'light' ? 'rgb(250, 250, 250)' : 'rgb(5, 8, 12)', 'problem_titles' => ['Lab structured problem'], 'acknowledged' => true,
                'activity_text' => 'lab: proposed change', 'adapters' => ['good', 'broken', 'fancy-query', 'timeline'],
                'adapter_text' => 'Good adapter Broken adapter Lab adapter failure', 'adapter_error' => 'Lab adapter failure', 'query' => ['summary' => ['queries' => 2, 'fetching' => 1, 'stale' => 1, 'errors' => 1]],
                'timeline_events' => ['middle', 'last'], 'after_unregister' => ['broken', 'fancy-query', 'timeline'],
                'bridge' => ['environment' => ['apiKey' => '[REDACTED]']], 'store_export' => ['environment' => ['apiKey' => '[REDACTED]']],
                'after_clear' => ['problems' => [], 'activity' => []], 'browser_titles' => ['Lab browser event', 'Lab promise rejection'],
                'after_diagnostics_cleanup' => ['Lab browser event', 'Lab promise rejection'], 'fallback_text' => 'Lab fallback',
                'render_problems' => [['source' => 'react', 'title' => 'Lab render failure']], 'palette' => $palette,
                'override_background' => 'rgb(50, 60, 70)', 'wrapper_background' => $palette['background'], 'fallback_background' => 'rgb(9, 13, 18)'];
        }

        return ['initial_panels' => 0, 'themes' => $themes, 'console_errors' => ['Error: Lab render failure'], 'external_requests' => []];
    }
}
