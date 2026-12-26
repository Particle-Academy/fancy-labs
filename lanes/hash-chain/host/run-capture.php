<?php

declare(strict_types=1);
use LabHashChain\DatabaseCapture;

require dirname(__DIR__).'/vendor/autoload.php';
try {
    $job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $private = json_decode(stream_get_contents(STDIN) ?: '{}', true, flags: JSON_THROW_ON_ERROR);
    $result = DatabaseCapture::run($job, $private);
    file_put_contents($job['run_dir'].'/hash-chain-result.json', json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Hash-chain capture failed ('.get_class($error).'): '.$error->getMessage()."\n");
    exit(1);
}
