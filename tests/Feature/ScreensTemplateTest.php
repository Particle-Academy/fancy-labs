<?php

namespace Tests\Feature;

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\ScreensTemplate\ScreensTemplateChecks;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ScreensTemplateTest extends TestCase
{
    public static function capture(): array
    {
        $spec = json_decode(file_get_contents(dirname(__DIR__, 2).'/lanes/screens-template/saved.json'), true, flags: JSON_THROW_ON_ERROR);
        $runtime = ['document' => $spec['expected'], 'refused' => ['code' => 'TOKEN_UNSAFE_FIELD', 'path' => '/document/children/0/props/href'], 'rendered_unsafe' => false];
        $browser = ['title' => 'A saved screen', 'strong' => ['Saved screen'], 'markdown_text' => 'Saved screen <not markup> *literal*', 'unsafe_elements' => 0,
            'chart' => ['labels' => ['Alpha', 'Missing', 'Zero', 'Delta'], 'label_x' => [0, 100, 200, 300], 'dots' => [['x' => 0, 'y' => 50], ['x' => 200, 'y' => 100], ['x' => 300, 'y' => 0]],
                'paths' => ['M0,50', 'M200,100L300,0'], 'path_samples' => array_map(static fn ($n) => ['x' => 200 + 100 * $n / 16, 'y' => 100 - 100 * $n / 16], range(0, 16)),
                'text' => 'Alpha Missing Zero Delta', 'accessible' => 'Visits: Alpha 4; Missing no value; Zero 0; Delta 8']];

        return ['php' => $runtime, 'node' => $runtime, 'browser' => ['php' => $browser, 'node' => $browser], 'console_errors' => [], 'external_requests' => [], 'errors' => []];
    }

    public function test_it_judges_the_original_trees_and_dom_observations(): void
    {
        $result = ScreensTemplateChecks::evaluate(self::capture(), 0);
        $this->assertSame([], $result['failures']);
        $this->assertCount(6, $result['steps']);
    }

    public function test_each_required_observation_has_an_independent_negative_control(): void
    {
        $controls = [
            'tree-parity' => static function (&$c): void {
                $c['node']['document']['children'][0]['children'][0] = 'different';
            },
            'text' => static function (&$c): void {
                $c['browser']['php']['title'] = '';
            },
            'markdown' => static function (&$c): void {
                $c['browser']['node']['strong'] = [];
            },
            'chart-gap' => static function (&$c): void {
                $c['browser']['php']['chart']['dots'][] = ['x' => 100, 'y' => 100];
            },
            'refused-field' => static function (&$c): void {
                $c['php']['refused'] = null;
                $c['php']['rendered_unsafe'] = true;
            },
            'browser-health' => static function (&$c): void {
                $c['console_errors'][] = 'a real browser error';
            },
        ];
        foreach ($controls as $check => $break) {
            $capture = self::capture();
            $break($capture);
            $result = ScreensTemplateChecks::evaluate($capture, 0);
            $this->assertSame([$check], array_values(array_unique(array_column($result['failures'], 'check'))), $check);
        }
    }

    public function test_missing_chart_labels_nan_geometry_and_a_lost_real_zero_are_refused(): void
    {
        foreach (['label', 'nan', 'zero', 'joined-line'] as $fault) {
            $capture = self::capture();
            $chart = &$capture['browser']['php']['chart'];
            match ($fault) {
                'label' => $chart['labels'][1] = '',
                'nan' => $chart['paths'][0] = 'MNaN,50',
                'zero' => $chart['dots'][1]['y'] = 50,
                'joined-line' => $chart['path_samples'][] = ['x' => 100, 'y' => 75],
            };
            $this->assertSame(['chart-gap'], array_values(array_unique(array_column(ScreensTemplateChecks::evaluate($capture, 0)['failures'], 'check'))), $fault);
            unset($chart);
        }
    }

    public function test_an_isolated_value_can_be_a_dot_without_a_zero_length_path(): void
    {
        $capture = self::capture();
        foreach (['php', 'node'] as $runtime) {
            $capture['browser'][$runtime]['chart']['paths'] = ['M200,100L300,0'];
        }
        $this->assertSame([], ScreensTemplateChecks::evaluate($capture, 0)['failures']);
    }

    public function test_missing_witnesses_and_nonzero_child_exits_fail_closed(): void
    {
        $this->assertNotEmpty(ScreensTemplateChecks::evaluate([], 0)['failures']);
        $this->assertSame(['browser-health'], array_values(array_unique(array_column(ScreensTemplateChecks::evaluate(self::capture(), 1)['failures'], 'check'))));
    }

    public function test_the_native_control_command_exits_one_when_a_receipt_is_invalid(): void
    {
        $directory = storage_path('framework/testing/missing-screen-control-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($directory);
        File::put($directory.'/invalid.json', '[]');
        $process = new Process([PHP_BINARY, base_path('lanes/screens-template/controls.php'), $directory.'/invalid.json', $directory.'/output'], base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.screens_template.timeout'));
        try {
            $process->run();
            $this->assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('candidate', $process->getErrorOutput());
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
