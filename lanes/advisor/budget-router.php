<?php

declare(strict_types=1);
use App\Lab\Advisor\AdvisorBudgetBroker;
use App\Lab\Sites\SiteBudgetRefused;
use Illuminate\Contracts\Console\Kernel;

// This separate process has the LAB's environment. The showcase host never does.
$token = (string) getenv('ADVISOR_LAB_TOKEN');
if ($token === '' || ! hash_equals($token, (string) ($_SERVER['HTTP_X_ADVISOR_LAB'] ?? '')) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json');
try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($raw) > 16384) {
        throw new RuntimeException('Budget message too large.');
    }
    $body = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    (new AdvisorBudgetBroker((int) getenv('ADVISOR_LAB_LANE')))->call($body);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => $e instanceof SiteBudgetRefused ? $e->getMessage() : 'advisor budget refused']);
}
