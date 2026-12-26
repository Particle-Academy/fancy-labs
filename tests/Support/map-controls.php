<?php

declare(strict_types=1);

/*
 * Capture the fixtures of MapChecksTest from REAL runs: the installed candidate
 * (`good`), and one copy of it per planted defect.
 *
 *   php scripts/worktree-artisan.php lab:install-candidate fancy-map <sha>
 *   php tests/Support/map-controls.php [name ...]
 *
 * Needs the candidate, node_modules, the capture browser and nothing else: no
 * model, no public tile server. The built fixture itself is never written to.
 */

use App\Lab\Map\MapChecks;
use App\Lab\Map\MapFixture;
use App\Lab\Map\MapRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$fixtures = base_path('tests/Fixtures/map');
$controls = require $fixtures.'/controls.php';
$built = (new MapFixture)->ensure(static function (string $m): void {
    echo $m, PHP_EOL;
})['dir'];
$work = storage_path('framework/testing/map-controls-'.bin2hex(random_bytes(6)));
$wrong = 0;

foreach (array_slice($argv, 1) ?: ['good', ...array_keys($controls)] as $name) {
    $expected = [];
    $dir = $built;
    if ($name !== 'good') {
        [$file, $from, $to, $expected] = $controls[$name];
        $dir = $work.'/'.$name.'/fixture';
        File::copyDirectory($built, $dir);
        if ($name === 'vendored-copy') {
            File::copyDirectory($dir.'/node_modules/@particle-academy/fancy-map/dist', $dir.'/app/vendored-map');
        }
        $code = File::get($dir.'/'.$file);
        if (substr_count($code, $from) !== ($name === 'vendored-copy' ? 2 : 1)) {
            throw new RuntimeException("{$name}: the code to change occurs ".substr_count($code, $from).' times.');
        }
        File::put($dir.'/'.$file, str_replace($from, $to, $code));
        (new MapFixture)->bundle($dir, static fn (string $m) => null);
    }
    $driver = (new MapRunner)->drive($work.'/'.$name.'/run', $dir);
    File::put($fixtures.'/'.($name === 'good' ? 'run-good' : 'broken-'.$name).'.json', json_encode($driver, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    $failed = array_column(MapChecks::evaluate($driver)['failures'], 'check');
    $wrong += $failed === $expected ? 0 : 1;
    echo str_pad($name, 18), $failed === $expected ? 'as expected  ' : 'DIFFERENT    ', json_encode($failed), $failed === $expected ? '' : '  expected '.json_encode($expected),
    '  ', json_encode($driver['errors']), PHP_EOL;
    if ($dir !== $built) {
        File::deleteDirectory($work.'/'.$name.'/fixture');
    }
}

echo $work, PHP_EOL;
exit($wrong === 0 ? 0 : 1);
