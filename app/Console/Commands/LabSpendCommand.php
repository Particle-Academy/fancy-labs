<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Spend\SpendBackfill;
use App\Lab\Spend\SpendTracker;
use Illuminate\Console\Command;

/** What the lab has spent (the Spend page's numbers), and the one-time backfill. */
final class LabSpendCommand extends Command
{
    protected $signature = 'lab:spend
        {action=summary : summary | recent | backfill}
        {--dry-run : backfill: count what would be recovered without writing}
        {--limit=20 : recent: how many calls}';

    protected $description = 'Show the lab\'s spend (totals, reserved, unpriced and unlinked calls), list recent paid calls, or backfill what older runs spent.';

    public function handle(SpendTracker $tracker, SpendBackfill $backfill): int
    {
        if ($this->argument('action') === 'backfill') {
            $report = $backfill->run((bool) $this->option('dry-run'));
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if ($this->argument('action') === 'recent') {
            $this->table(['id', 'at', 'kind', 'purpose', 'model', 'run', 'lane', 'cost', 'reserved', 'approval', 'budget'], array_map(static fn (array $r): array => [
                $r['id'], $r['at'], $r['kind'] ?? '?', $r['purpose'], $r['model'], $r['run_id'] ?? '', $r['lane_id'] ?? '',
                $r['cost_usd'] === null ? 'unpriced' : sprintf('$%.4f', $r['cost_usd']), $r['reserved_usd'] === null ? '' : sprintf('$%.4f', $r['reserved_usd']),
                $r['approval'] ?? '', $r['budget'] ?? '',
            ], $tracker->recent((int) $this->option('limit'))));

            return self::SUCCESS;
        }
        if ($this->argument('action') !== 'summary') {
            $this->error('The action is summary, recent or backfill.');

            return self::FAILURE;
        }
        $t = $tracker->totals();
        $this->table(['all time', 'this month', 'today', 'reserved now', 'calls', 'unpriced', 'no approval or budget', 'backfilled'], [[
            sprintf('$%.4f', $t['all']), sprintf('$%.4f', $t['month']), sprintf('$%.4f', $t['today']), sprintf('$%.4f', $t['reserved']),
            $t['calls'], $t['unpriced'], $t['unlinked'], $t['backfilled'],
        ]]);
        $this->call('lab:budget');
        $this->call('lab:alert');

        return self::SUCCESS;
    }
}
