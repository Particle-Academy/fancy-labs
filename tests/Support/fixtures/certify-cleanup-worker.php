<?php

declare(strict_types=1);

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$root = realpath($argv[1] ?? '');
$testing = realpath(dirname(__DIR__, 3).'/storage/framework/testing');
$seconds = (int) ($argv[2] ?? 0);
if (getenv('APP_ENV') !== 'testing' || $root === false || $testing === false
    || ! str_starts_with(str_replace('\\', '/', $root), str_replace('\\', '/', $testing).'/certify-cleanup-')
    || $seconds < 1 || $seconds > 5) {
    throw new RuntimeException('Only a bounded private cleanup fixture may run.');
}
$input = new InputStream;
$git = new Process(['git', '--git-dir='.$root.'/repo/.git', '--work-tree='.$root.'/repo', 'hash-object', '--stdin'],
    $root.'/decoy', ['GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_COMMON_DIR' => false, 'GIT_INDEX_FILE' => false,
        'GIT_CEILING_DIRECTORIES' => $root], $input, 10);
$git->start();
file_put_contents($root.'/ready.json', json_encode(['pid' => getmypid(), 'git_wrapper_pid' => $git->getPid()], JSON_THROW_ON_ERROR));
// Deliberately ignores the cancellation marker: the reaper must verify and
// terminate actual descendants rather than trusting wrappers or a polite child.
$until = microtime(true) + $seconds;
while (microtime(true) < $until) {
    $git->isRunning();
    usleep(10000);
}
file_put_contents($root.'/late-child.txt', 'The child outlived cleanup.');
$input->close();
$git->stop();
