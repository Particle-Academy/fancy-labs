<?php

declare(strict_types=1);

/*
 * Capture the fixtures of InertiaServerJsChecksTest from REAL runs: the good one
 * from the installed candidate, and one per planted defect from a copy of it.
 *
 *   php scripts/worktree-artisan.php lab:install-candidate fancy-inertia-server-js <sha>
 *   php tests/Support/inertia-server-js-controls.php [name ...]     (`good` for run-good)
 *
 * Needs the candidate, node_modules, the capture browser and nothing else: no
 * model, no network. The installed candidate itself is never written to.
 */

use App\Lab\Certify\FixtureRuntime;
use App\Lab\InertiaServer\InertiaServerJsChecks;
use App\Lab\InertiaServer\InertiaServerJsRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$fixtures = base_path('tests/Fixtures/inertia-server-js');
$controls = require $fixtures.'/controls.php';
$installed = (new FixtureRuntime)->npmBase(InertiaServerJsRunner::REPO);
if ($installed === base_path()) {
    fwrite(STDERR, "Install a candidate first.\n");
    exit(1);
}
$work = storage_path('framework/testing/inertia-js-controls-'.bin2hex(random_bytes(6)));
$wrong = 0;

foreach (array_slice($argv, 1) ?: ['good', ...array_keys($controls)] as $name) {
    $runtime = $installed;
    $expected = [];
    if ($name !== 'good') {
        [$file, $from, $to, $expected] = $controls[$name];
        $runtime = $work.'/'.$name.'/runtime';
        File::copyDirectory($installed, $runtime);
        $path = $runtime.'/node_modules/@particle-academy/fancy-inertia-server/dist/'.$file;
        $code = File::get($path);
        if (substr_count($code, $from) !== 1) {
            throw new RuntimeException("{$name}: the code to break occurs ".substr_count($code, $from).' times.');
        }
        File::put($path, str_replace($from, $to, $code));
    }
    $capture = (new InertiaServerJsRunner)->capture($runtime, $work.'/'.$name.'/run');
    unset($capture['state']);
    File::put($fixtures.'/'.($name === 'good' ? 'run-good' : 'broken-'.$name).'.json', json_encode($capture, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    $failed = array_column(InertiaServerJsChecks::evaluate($capture)['failures'], 'check');
    $http = array_column(InertiaServerJsChecks::evaluateHttp($capture)['failures'], 'check');
    $wrong += $failed === $expected ? 0 : 1;
    echo str_pad($name, 18), $failed === $expected ? 'as expected  ' : 'DIFFERENT    ', json_encode($failed), '  http ', json_encode($http), '  ', json_encode($capture['errors']), PHP_EOL;
}

File::deleteDirectory($work);
exit($wrong === 0 ? 0 : 1);
