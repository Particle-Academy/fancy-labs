<?php

declare(strict_types=1);

use App\Lab\Owner\StepUpTrail;
use ChangeCouncil\Audit\AuditLog;
use ChangeCouncil\Models\AuditEvent;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if ($app->make('db')->connection()->getDriverName() !== 'sqlite') {
    throw new RuntimeException('The browser fixture requires its private SQLite database.');
}
echo json_encode([
    'events' => AuditEvent::query()->orderBy('seq')->get()->map(static function ($event): array {
        $data = is_array($event->data) ? $event->data : json_decode((string) $event->data, true);

        return ['type' => $event->type, 'reason' => $data['reason'] ?? null, 'break_glass' => $data['break_glass'] ?? null];
    })->all(),
    'trail' => StepUpTrail::all(),
    'chain' => $app->make(AuditLog::class)->verify(),
], JSON_THROW_ON_ERROR);
