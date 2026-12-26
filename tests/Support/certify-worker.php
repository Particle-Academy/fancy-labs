<?php

declare(strict_types=1);

// A separate real lab:certify process, using ONLY the parent's synthetic key,
// copied SQLite evidence and local bare remote. The pause is after a real add,
// outside Git's index lock, where a second clone sync used to erase the write.
use App\Lab\Certify\PythonCoverageCorrections;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\Support\CertifyWorkerProtocol;
use Tests\Support\ProviderKeys;
use Tests\Support\PythonCorrectionFixturePolicy;

require dirname(__DIR__, 2).'/vendor/autoload.php';
try {
    if (getenv('APP_ENV') !== 'testing') {
        throw new RuntimeException('The certificate test worker runs only under APP_ENV=testing.');
    }
    ProviderKeys::blankEnvironment();
    $fixtureJson = file_get_contents($argv[1]);
    $fixture = json_decode($fixtureJson, true, 512, JSON_THROW_ON_ERROR);
    $fixtureObject = json_decode($fixtureJson, false, 512, JSON_THROW_ON_ERROR);
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $testing = realpath(storage_path('framework/testing'));
    $root = realpath($fixture['root']);
    if ($testing === false || $root === false || ! str_starts_with(str_replace('\\', '/', $root), str_replace('\\', '/', $testing).'/')) {
        throw new RuntimeException('The certificate test fixture must be under testing storage.');
    }
    config($fixture['config']);
    $evidence = realpath($root.'/evidence.sqlite');
    if ($evidence === false || config('database.default') !== 'sqlite'
        || realpath((string) config('database.connections.sqlite.database')) !== $evidence) {
        throw new RuntimeException('The certificate test worker requires the parent\'s copied SQLite fixture.');
    }
    // This child boots outside Tests\TestCase. Its copied evidence contains only
    // synthetic test lanes, so use the same explicit fixture policy as the parent.
    // Production correction records and their validation are unchanged.
    foreach (['python_corrections', 'python_canonical_bindings'] as $field) {
        if (! is_object($fixtureObject) || ! is_array($fixtureObject->{$field} ?? null)
            || ! is_array($fixture[$field] ?? null) || ! array_is_list($fixture[$field])) {
            throw new RuntimeException('The certificate test worker requires its explicit parent correction registry and canonical binding list.');
        }
    }
    $app->instance(PythonCoverageCorrections::class, PythonCorrectionFixturePolicy::make($fixture['python_corrections'], $fixture['python_canonical_bindings']));
    CertifyWorkerProtocol::start($root, $fixture['version'], $fixture['protocol_nonce'] ?? null, $fixture['broken_clone_lock'] ?? false);
    require __DIR__.'/certify-lock-observer.php';
    Process::fake(function (PendingProcess $pending) use ($fixture): ProcessResult {
        $cancelled = static function () use ($fixture): void {
            if (is_file($fixture['root'].'/cancel')) {
                throw new RuntimeException('The parent cancelled the private certificate worker.');
            }
        };
        $cancelled();
        $operation = CertifyWorkerProtocol::gitOperation($pending->command);
        CertifyWorkerProtocol::emit('git-start', ['operation' => $operation]);
        $real = new NativeProcess($pending->command, $pending->path, $pending->environment, timeout: 30);
        $real->start();
        try {
            while ($real->isRunning()) {
                $cancelled();
                $real->checkTimeout();
                usleep(10000);
            }
        } catch (Throwable $exception) {
            $real->stop();
            throw $exception;
        }
        $cancelled();
        CertifyWorkerProtocol::emit('git-finish', ['operation' => $operation, 'code' => $real->getExitCode()]);
        if ($real->isSuccessful() && $operation === 'add' && $fixture['pause']) {
            CertifyWorkerProtocol::emit('paused');
            file_put_contents($fixture['root'].'/staged', 'ready');
            $deadline = microtime(true) + 15;
            while (! is_file($fixture['root'].'/release')) {
                $cancelled();
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Parent did not release staged publisher.');
                }
                usleep(10000);
            }
            $cancelled();
            CertifyWorkerProtocol::emit('resumed');
        }

        return new ProcessResult($real);
    });
    file_put_contents($fixture['root'].'/started-'.$fixture['version'], 'ready');
    $exit = Artisan::call('lab:certify', ['package' => 'holy-sheet', 'version' => $fixture['version'], 'commit' => $fixture['commit']]);
    CertifyWorkerProtocol::emit('command-exit', ['code' => $exit]);
    echo Artisan::output();
    exit($exit);
} catch (Throwable $e) {
    // Laravel's installed console exception handler can otherwise return a
    // zero process exit for a top-level fixture failure after bootstrap.
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
