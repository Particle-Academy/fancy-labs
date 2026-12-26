<?php

declare(strict_types=1);

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';

// All behavioural evidence comes from real HTTP; this leg records installation.
lab_run($doc, [], 'fancy-x-files', 'particle-academy/fancy-x-files', (string) $job['out']);
