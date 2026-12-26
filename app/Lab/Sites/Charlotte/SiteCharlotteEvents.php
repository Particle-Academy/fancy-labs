<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use Charlotte\Events\Event;
use Charlotte\Events\EventLog;
use Illuminate\Support\Facades\DB;

/** Mirror the published event stream into the existing lane feed as it happens. */
final readonly class SiteCharlotteEvents implements EventLog
{
    public function __construct(private EventLog $events, private SiteCharlotteScope $scope) {}

    public function append(string $session, string $type, array $actor, array $data): Event
    {
        $event = $this->events->append($session, $type, $actor, $data);
        $log = $this->scope->log();
        if ($log === null || ! in_array($type, ['tool.call', 'tool.result', 'message.completed'], true)) {
            return $event;
        }
        $record = DB::table('charlotte_sessions')->where('id', $session)->sole();
        $this->scope->page($record->tenant_key, $record->page_key);
        match ($type) {
            'tool.call' => $log->append('tool_call', ['tool' => $data['tool'], 'arguments' => $data['args']]),
            'tool.result' => $log->append('tool_result', ['tool' => $data['tool'], 'result' => $data['summary'], 'truncated' => $data['truncated']]),
            'message.completed' => $log->append('thought', ['text' => $data['text']]),
        };

        return $event;
    }

    public function after(string $session, int $after, int $limit = 200): array
    {
        return $this->events->after($session, $after, $limit);
    }

    public function latest(string $session): int
    {
        return $this->events->latest($session);
    }
}
