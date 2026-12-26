<?php

declare(strict_types=1);

/** Private finite controls: source capture, host record, fresh output, optional --shared-only. No credit or registry writes. */
use App\Lab\Heuristics\CollectorChecks;
use App\Lab\Heuristics\CollectorPackages;
use App\Lab\Heuristics\CollectorRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;

[$input, $hostRecord, $out] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if (! is_file($input.'/collector-fixture.json') || ! is_file($hostRecord) || $out === '' || file_exists($out)) {
    throw new RuntimeException('Expected an existing source capture, its host record and a new output directory.');
}
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'APP_ENV' => 'testing',
    'FLABS_REPORT_LAB_ERRORS' => 'false', 'FLABS_FILE_LEARNINGS' => 'false', 'ANTHROPIC_API_KEY' => '', 'OPENAI_API_KEY' => ''] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$fixture = json_decode(File::get($input.'/collector-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
$job = json_decode(File::get($input.'/collector-job.json'), true, flags: JSON_THROW_ON_ERROR);
$host = json_decode(File::get($hostRecord), true, flags: JSON_THROW_ON_ERROR);
config(['lab.kit_site.php' => $job['php'], 'lab.kit_site.playwright' => $job['playwright'], 'lab.heuristics_collector.poll_timeout' => 3]);
File::ensureDirectoryExists($out);
$source = $fixture['dir'].'/node_modules/'.CollectorPackages::NAME;
$normal = static fn (string $path): string => PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('\\', '/', $path)) : str_replace('\\', '/', $path);
$copy = static function (string $from, string $to) use (&$copy, $normal): void {
    if (is_link($from) || $normal((string) realpath($from)) !== $normal($from)) {
        throw new RuntimeException('Control copies refuse linked sources.');
    }
    File::ensureDirectoryExists($to);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry) {
        $path = $entry->getPathname();
        if (is_link($path) || $normal((string) realpath($path)) !== $normal($path)) {
            throw new RuntimeException('Control copies refuse junctions and file links.');
        }
        $entry->isDir() ? $copy($path, $to.'/'.$entry->getFilename()) : copy($path, $to.'/'.$entry->getFilename());
    }
};
$mutants = [
    'unchanged' => null,
    'denied-consent-attaches' => ['let consented = false;', 'let consented = true;', 'npm.consent'],
    'navigation-compares-redacted' => ["const emitView = (afterSignal) => {\n    const p = path();", "const emitView = (afterSignal) => {\n    const p = redactPath(path());", 'npm.navigation'],
    'raw-path-policy' => ['const policy = typeof opts.redactPaths === "function" ? opts.redactPaths : opts.redactPaths === false ? (p) => p : redactPath;', 'const policy = (p) => p;', 'npm.privacy'],
    'exclusions-removed' => ['const excluded = (p) => isPathExcluded(p, opts.excludePaths);', 'const excluded = (p) => false;', 'npm.exclusions'],
    'throwing-policy-bypassed' => ['const policy = typeof opts.redactPaths === "function" ? opts.redactPaths : opts.redactPaths === false ? (p) => p : redactPath;', 'const policy = (p) => p;', 'npm.policy'],
    'opt-out-ignored' => ['opts.redactPaths === false ? (p) => p : redactPath', 'redactPath', 'npm.policy'],
    'browser-import-restored' => ['script-import', '', 'instrument'],
    // Scope each planted package fault to its row's isolated site key. Every
    // other row and legacy scenario still runs and must remain green.
    'row-default-consent' => ['const track = resolveTrack(opts.track, opts.collect ?? "analytics");',
        'if (opts.siteKey.includes("0013-")) opts = {...opts, consent: true}; const track = resolveTrack(opts.track, opts.collect ?? "analytics");',
        'npm.0013-consent-denied-by-default', true],
    'row-view-missing' => ['const track = resolveTrack(opts.track, opts.collect ?? "analytics");',
        'const track = resolveTrack(opts.track, opts.collect ?? "analytics"); if (opts.siteKey.includes("0014-")) track.pageview = false;',
        'npm.0014-consent-enables-one-view', true],
    'row-withdrawal-ignored' => ["setConsent(granted) {\n      consented = granted;",
        "setConsent(granted) {\n      if (opts.siteKey.includes(\"0015-\") && !granted) return;\n      consented = granted;",
        'npm.0015-withdrawal-drops-unsent-events', true],
    'row-title-unbounded' => ['buffer.add(safe);',
        'if (opts.siteKey.includes("0016-") && safe.name === "ui.view") safe.title = document.title; buffer.add(safe);',
        'npm.0016-bounded-title-and-control-name', true],
    'row-input-value-leaks' => ['buffer.add(safe);',
        'if (opts.siteKey.includes("0017-") && safe.name === "ui.activate") safe.target = {...safe.target, name: document.querySelector("input").value}; buffer.add(safe);',
        'npm.0017-form-values-never-label-controls', true],
];
if (($argv[4] ?? '') === '--shared-only') {
    $mutants = array_filter($mutants, static fn (string $name): bool => $name === 'unchanged' || str_starts_with($name, 'row-'), ARRAY_FILTER_USE_KEY);
}
$summary = [];
foreach ($mutants as $name => $mutation) {
    $dir = $out.'/'.$name;
    $moduleRoot = $dir.'/fixture/node_modules/'.CollectorPackages::NAME;
    $copy(str_replace('\\', '/', (string) realpath($source)), $moduleRoot);
    $record = $fixture;
    $record['dir'] = $dir.'/fixture';
    if ($mutation !== null) {
        [$before, $after, $expected] = $mutation;
        if ($before === 'script-import') {
            File::append($moduleRoot.'/dist/fancy-heuristics.global.min.js', "\nfunction unusedLabControl(){ return import('fixture-only'); }\n");
        } else {
            $matches = 0;
            foreach (glob($moduleRoot.'/dist/*.js') as $file) {
                $text = File::get($file);
                $count = substr_count($text, $before);
                if ($count > 0) {
                    $matches += $count;
                    File::put($file, str_replace($before, $after, $text));
                }
            }
            if ($matches !== 1) {
                throw new RuntimeException('The candidate no longer matches control '.$name.'.');
            }
        }
    }
    foreach ($record['modules'] as $file => &$module) {
        $module = ['sha256' => hash_file('sha256', $moduleRoot.'/'.$file), 'bytes' => filesize($moduleRoot.'/'.$file)];
    }
    unset($module);
    foreach ($record['bundles'] as &$bundle) {
        $bundle = ['file' => $bundle['file']] + $record['modules'][$bundle['file']];
    }
    unset($bundle);
    $capture = (new CollectorRunner)->execute($record, $host, $dir.'/capture');
    $judged = CollectorChecks::evaluate($capture['result'], $capture['fixture'], $capture['exit']);
    $failures = array_column($judged['failures'], 'check');
    $complete = $capture['exit'] === 0 && ($capture['result']['errors'] ?? null) === [];
    $pass = $name === 'unchanged' ? $failures === [] : $complete && (($mutation[3] ?? false) ? $failures === [$expected] : in_array($expected, $failures, true));
    $summary[$name] = ['proved' => $pass, 'driver_exit' => $capture['exit'], 'complete_transport' => $complete, 'failed_checks' => $failures];
    File::put($out.'/CONTROLS.json', json_encode(['candidate_commit' => $fixture['candidate']['commit'], 'controls_only' => true,
        'no_registry_or_credit_writes' => true, 'results' => $summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    if (! $pass) {
        fwrite(STDERR, 'The named failure was not proved: '.$name."\n");
        exit(1);
    }
}
echo json_encode(['proved' => count($summary), 'all' => true], JSON_THROW_ON_ERROR)."\n";
