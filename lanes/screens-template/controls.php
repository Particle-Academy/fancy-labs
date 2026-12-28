<?php

declare(strict_types=1);

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\ScreensTemplate\ScreensTemplateChecks;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

// Finite native controls, only in an owned worktree. Existing evidence is kept.
try {
    $base = dirname(__DIR__, 2);
    require $base.'/vendor/autoload.php';
    $app = require $base.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $fixture = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    ScreensTemplateFixture::verify($fixture);
    $directory = $argv[2];
    if (file_exists($directory)) {
        throw new RuntimeException('Existing saved-screen control evidence is preserved.');
    }
    File::ensureDirectoryExists($directory);
    $source = file_get_contents(__DIR__.'/host/main.tsx');
    $phpSource = file_get_contents(__DIR__.'/fill.php');
    $driverSource = file_get_contents(__DIR__.'/driver.mjs');
    $controls = [
        'tree-parity' => ['driver' => ["  const dist = resolve(job.fixture.dir, 'browser/dist');", "  result.node.document.id = 'planted-node-id';\n  const dist = resolve(job.fixture.dir, 'browser/dist');"]],
        'text' => ['host' => ['<Text data-observed-title>{children}</Text>', '<Text data-observed-title>planted text</Text>']],
        'markdown' => ['host' => ['dangerouslySetInnerHTML={{ __html: renderMarkdown(value) }} />', '>{value}</div>']],
        'chart-gap' => ['host' => ["value === '-' ? null : value", "value === '-' ? 0 : value"]],
        'refused-field' => ['php' => ['    \\FancyTemplate\\Template::render($input->template, $input->data, $options);', '    // Planted: the unsafe scenario was never exercised.']],
        'browser-health' => ['host' => ["const response = await fetch('/filled.json');", "console.error('planted browser error');\nconst response = await fetch('/filled.json');"]],
    ];
    $results = [];
    foreach ($controls as $check => $change) {
        $run = $directory.'/'.$check;
        File::ensureDirectoryExists($run);
        $driver = $driverSource;
        $php = $phpSource;
        if (isset($change['host'])) {
            // Nested below the retained browser host, so its unchanged installed
            // modules resolve naturally without links or an install for each fault.
            $host = $fixture['dir'].'/browser/controls/'.basename($directory).'-'.$check;
            if (file_exists($host)) {
                throw new RuntimeException('Existing browser fault evidence is preserved.');
            }
            File::copyDirectory(__DIR__.'/host', $host);
            [$find, $replace] = $change['host'];
            if (substr_count($source, $find) !== 1) {
                throw new RuntimeException('The '.$check.' fault anchor changed.');
            }
            File::put($host.'/main.tsx', str_replace($find, $replace, $source));
            $build = new Process([(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build'], $host,
                KitProcessEnv::make($run.'/unused.sqlite'), null, (int) config('lab.screens_template.build_timeout'));
            $build->run();
            File::put($run.'/build.log', 'exit '.var_export($build->getExitCode(), true)."\n".$build->getOutput().$build->getErrorOutput());
            if (! $build->isSuccessful()) {
                throw new RuntimeException('The planted '.$check.' host did not build; no kill is claimed.');
            }
            $driver = str_replace("resolve(job.fixture.dir, 'browser/dist')", 'resolve('.json_encode(str_replace('\\', '/', $host.'/dist'), JSON_THROW_ON_ERROR).')', $driver);
        }
        foreach (['driver', 'php'] as $kind) {
            if (! isset($change[$kind])) {
                continue;
            }
            [$find, $replace] = $change[$kind];
            if (substr_count($$kind, $find) !== 1) {
                throw new RuntimeException('The '.$check.' fault anchor changed.');
            }
            $$kind = str_replace($find, $replace, $$kind);
        }
        File::put($run.'/driver.mjs', $driver);
        File::put($run.'/fill.php', $php);
        File::copy(__DIR__.'/saved.json', $run.'/saved.json');
        $job = ['fixture' => $fixture, 'saved' => $run.'/saved.json', 'playwright' => (string) config('lab.kit_site.playwright')];
        foreach (['ready_timeout', 'timeout', 'width', 'height', 'max_console_entries', 'path_samples'] as $key) {
            $job[$key] = (int) config('lab.screens_template.'.$key);
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::put($run.'/job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        foreach ([[(string) config('lab.kit_site.php'), $run.'/fill.php', $run.'/job.json', $run.'/php-result.json'],
            [(string) config('lab.lanes.node'), $run.'/driver.mjs', $run.'/job.json', $run.'/result.json']] as $index => $command) {
            $process = new Process($command, base_path(), KitProcessEnv::make($run.'/unused.sqlite'), null, $job['timeout']);
            $process->run();
            File::put($run.'/child-'.$index.'.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
            if (! $process->isSuccessful()) {
                throw new RuntimeException('The planted '.$check.' child did not finish; no kill is claimed.');
            }
        }
        $capture = json_decode(File::get($run.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
        $judged = ScreensTemplateChecks::evaluate($capture, 0);
        $failed = array_values(array_unique(array_column($judged['failures'], 'check')));
        File::put($run.'/verdict.json', json_encode($judged, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if ($failed !== [$check]) {
            throw new RuntimeException('The '.$check.' control failed the wrong checks: '.implode(', ', $failed));
        }
        $results[$check] = ['child_exit' => 0, 'failed_checks' => $failed];
    }
    ScreensTemplateFixture::verify($fixture);
    File::put($directory.'/controls.json', json_encode(['caught' => count($results), 'total' => count($controls), 'cost_usd' => 0, 'controls' => $results], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    echo count($results).'/'.count($controls)." native planted controls caught; original candidate and browser bytes unchanged.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
