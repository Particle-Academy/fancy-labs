<?php

declare(strict_types=1);

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, flags: JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';
lab_run($doc, [], 'teachers-aid', 'particle-academy/teachers-aid', (string) $job['out']);
