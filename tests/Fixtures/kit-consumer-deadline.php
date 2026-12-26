<?php

declare(strict_types=1);

namespace App\Lab\KitSite {
    // Isolated child only: observe the real requested OS wait, and optionally
    // inject a deterministic scheduling overrun without changing any budget.
    function usleep(int $micros): void
    {
        $GLOBALS['fixture_kit_waits'][] = $micros;
        \usleep($micros + (($GLOBALS['fixture_kit_overrun'] ?? false) ? 1_000_000 : 0));
    }
}

namespace {
    use App\Lab\KitSite\KitSiteServer;
    use Illuminate\Contracts\Console\Kernel;
    use Symfony\Component\Process\Exception\ProcessTimedOutException;
    use Symfony\Component\Process\Process;

    $root = dirname(__DIR__, 2);
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $mode = $argv[1] ?? '';
    if (! in_array($mode, ['total', 'idle', 'overrun'], true)) {
        throw new RuntimeException('Unknown isolated deadline fixture.');
    }
    $GLOBALS['fixture_kit_waits'] = [];
    $GLOBALS['fixture_kit_overrun'] = $mode === 'overrun';
    config(['lab.kit_site.server_poll_ms' => $mode === 'overrun' ? 10 : 1000]);
    $timeout = $mode === 'idle' ? 3.0 : ($mode === 'overrun' ? 0.1 : 0.5);
    $consumer = new Process([PHP_BINARY, '-r', 'usleep(750000);'], $root, null, null, $timeout);
    if ($mode === 'idle') {
        $consumer->setIdleTimeout(0.1);
    }
    $timedOut = $idle = false;
    try {
        (new KitSiteServer('unused', 'unused'))->run($consumer);
    } catch (ProcessTimedOutException $error) {
        $timedOut = true;
        $idle = $error->isIdleTimeout();
    }
    echo json_encode(['mode' => $mode, 'requested_micros' => $GLOBALS['fixture_kit_waits'], 'timed_out' => $timedOut,
        'idle_timeout' => $idle, 'running' => $consumer->isRunning(), 'fixture_only' => true], JSON_THROW_ON_ERROR);
}
