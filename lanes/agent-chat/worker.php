<?php

/*
 * The `agent-chat` benchmark's queue worker: runs every chat turn (fancy-chat-php's
 * queued RunTurn job) with the same host bindings as the HTTP process
 * (lab-host.php). Run with the host as the working directory:
 *
 *   php -d auto_prepend_file=<record-classes.php> worker.php
 *
 * It works the `database` queue until the driver writes AC_GATES/stop-worker.open,
 * then EXITS NORMALLY, so the class recorder's shutdown function writes what this
 * process loaded (a killed process would record nothing).
 */

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Output\ConsoleOutput;

define('LAB_CHAT_WORKER', true);

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
require __DIR__.'/lab-host.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$output = new ConsoleOutput;
$stop = getenv('AC_GATES').'/stop-worker.open';
fwrite(STDOUT, '{"worker":'.getmypid()."}\n");

while (! is_file($stop)) {
    $kernel->call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1], $output);
    usleep(100_000);
}

fwrite(STDOUT, "worker stopped\n");
