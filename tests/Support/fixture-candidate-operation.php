<?php

declare(strict_types=1);

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\ScopedGitFixture;

// Record setup separately from transaction entry. A missing fetch-stage marker
// must not erase where a slow or dead private worker actually stopped.
$traceRoot = realpath((string) ($argv[1] ?? ''));
$traceAnchor = realpath(dirname(__DIR__, 2).'/storage/framework/testing');
$traceRole = $argv[4] ?? '';
if ($traceRoot === false || $traceAnchor === false || ! in_array($traceRole, ['first', 'second'], true)
    || ! str_starts_with(str_replace('\\', '/', $traceRoot), str_replace('\\', '/', $traceAnchor).'/candidate-restore-')) {
    throw new RuntimeException('Invalid isolated test trace root.');
}
$tracePath = $traceRoot.'/'.$traceRole.'.phases.jsonl';
$trace = static function (string $phase, array $details = []) use ($tracePath): void {
    file_put_contents($tracePath, json_encode(['at' => microtime(true), 'phase' => $phase, 'pid' => getmypid(), 'details' => $details], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
};
$trace('entered');

// No inherited service connection can be used by this isolated test helper.
foreach (array_keys(getenv()) as $key) {
    if (str_starts_with(strtoupper($key), 'DB_') || strtoupper($key) === 'FLABS_DB_DATABASE') {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'FLABS_DB_DATABASE' => ':memory:', 'DB_URL' => ''] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$trace('before-autoload');
require dirname(__DIR__, 2).'/vendor/autoload.php';
$trace('after-autoload');
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$trace('before-bootstrap');
$app->make(Kernel::class)->bootstrap();
$trace('after-bootstrap');
[$script, $root, $repo, $commit, $role] = $argv;
if (! in_array($repo, ['fancy-sign-php', 'fine-print'], true) || ! in_array($role, ['first', 'second'], true)
    || ! str_starts_with(str_replace('\\', '/', (string) realpath($root)), str_replace('\\', '/', storage_path('framework/testing/')).'candidate-restore-')) {
    throw new RuntimeException('Invalid isolated test operation.');
}
config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.sign.root' => $root.'/sign']);
Process::fake(function (PendingProcess $process) use ($root, $repo, $commit, $role, $trace) {
    $command = (array) $process->command;
    $trace('before-git-fixture', ['operations' => array_values(array_intersect($command, ['init', 'config', 'remote', 'fetch', 'checkout', 'rev-parse']))]);
    if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
        $trace('after-local-git');

        return $metadata;
    }
    if (in_array('fetch', $command, true)) {
        $trace('transaction-entered');
        File::put($root.'/'.$role.'.started', 'started');
        if ($role === 'first') {
            $deadline = microtime(true) + 10;
            while (! is_file($root.'/release-first')) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Parent did not release the test transaction.');
                }
                usleep(20000);
            }
        }
        $tree = (string) $process->path;
        File::ensureDirectoryExists($tree.'/.git');
        File::put($tree.'/composer.json', json_encode(['name' => $repo === 'fine-print' ? 'particle-academy/fine-print' : 'particle-academy/fancy-sign']));
        File::put($tree.'/source.php', $commit);
    }

    return Process::result(in_array('rev-parse', $command, true) ? $commit : '');
});
$trace('before-install');
(new CandidateInstaller($root))->install($repo, $commit);
$trace('after-install');
echo "done\n";
