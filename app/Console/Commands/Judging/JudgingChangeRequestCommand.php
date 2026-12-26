<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Rounds\ChangeRequests;
use InvalidArgumentException;
use RuntimeException;

final class JudgingChangeRequestCommand extends JudgingCommand
{
    protected $signature = 'judging:change-request {lane} {round : 1 or 2}
        {--tester= : who is asking (a person or an agent name)}
        {--tester-kind=human : human or agent}
        {--text-file= : the request, stored verbatim}
        {--items-file= : JSON list of acceptance items: {text, weight?, targets?: [C..], predicate?: {type: text_present|text_absent|route_status, ...}}}';

    protected $description = 'Record a tester\'s change request on a DONE lane, verbatim, with its acceptance items (0 ok, 2 refused)';

    public function handle(ChangeRequests $requests): int
    {
        try {
            $text = is_file((string) $this->option('text-file')) ? (string) file_get_contents((string) $this->option('text-file')) : throw new InvalidArgumentException('--text-file is required.');
            $items = is_file((string) $this->option('items-file')) ? json_decode((string) file_get_contents((string) $this->option('items-file')), true) : null;
            if (! is_array($items)) {
                throw new InvalidArgumentException('--items-file must be a JSON list.');
            }
            $cr = $requests->submit((int) $this->argument('lane'), (int) $this->argument('round'), (string) $this->option('tester-kind'), (string) $this->option('tester'), $text, $items);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line("Lane {$cr['lane_id']} round {$cr['round']}: stored verbatim (sha256 {$cr['text_sha256']}) from {$cr['tester_kind']} {$cr['tester']}");
        foreach ($cr['items'] as $i) {
            $this->line(sprintf('  %-7s %-10s %s%s', $i['id'], $i['kind'], $i['text'], $i['targets'] ? '  targets '.implode(',', $i['targets']) : ''));
        }
        $this->line('Next: the builder continues and reports DONE; then judging:collect --lane='.$cr['lane_id'].' --round='.$cr['round'].' and judging:round.');

        return self::SUCCESS;
    }
}
