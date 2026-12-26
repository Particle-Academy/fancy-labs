<?php

declare(strict_types=1);

// Force requests through the real Laravel kernel: a starter's static robots.txt
// must never masquerade as the selected package's response.
$_SERVER['SCRIPT_FILENAME'] = getcwd().'/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require getcwd().'/index.php';
