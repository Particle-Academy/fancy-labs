<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    echo 'ready';

    return;
}
file_get_contents('php://input');
file_put_contents(getenv('FLABS_TEST_HTTP_LOG'), json_encode(['path' => $path,
    'key' => $_SERVER['HTTP_X_EXAMPLE_KEY'] ?? null], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
if ($path === '/cross') {
    $target = getenv('FLABS_TEST_HTTP_TARGET');
    if (preg_match('#^http://127\.0\.0\.1:[0-9]+$#D', $target) !== 1) {
        http_response_code(500);

        return;
    }
    header('Location: '.$target.'/received', true, 302);

    return;
}
if ($path === '/same') {
    header('Location: /received', true, 307);

    return;
}
header('Content-Type: application/json');
echo '{"received":true}';
