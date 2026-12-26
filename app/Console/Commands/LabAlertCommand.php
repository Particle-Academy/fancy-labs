<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Spend\LabBudgets;
use App\Lab\Spend\SpendAlerts;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Alert levels on spend, from the CLI; the Spend page (/spend) does the same.
 * A fired alert shows in the "Needs you?" banner until it is acknowledged.
 */
final class LabAlertCommand extends Command
{
    protected $signature = 'lab:alert
        {action=list : list | add | remove | ack | firings}
        {id? : the alert id (remove) or firing id (ack)}
        {--budget= : the budget name or id the alert watches}
        {--total : watch total lab spend instead of a budget}
        {--percent= : fire at this percent of the budget\'s cap}
        {--amount= : fire at this many USD spent}
        {--period=monthly : for a total-spend alert: one_off | daily | monthly}
        {--note= : why}
        {--by= : who is doing this: owner, or the agent\'s name (required for changes)}';

    protected $description = 'List, add or remove spend alert levels (per budget, or on total spend), and acknowledge alerts that fired.';

    public function handle(SpendAlerts $alerts, LabBudgets $budgets): int
    {
        try {
            return match ($this->argument('action')) {
                'list' => $this->list($alerts),
                'firings' => $this->firings($alerts),
                'add' => $this->add($alerts, $budgets),
                'remove' => $this->remove($alerts),
                'ack' => $this->ack($alerts),
                default => throw new InvalidArgumentException('The action is list, add, remove, ack or firings.'),
            };
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function list(SpendAlerts $alerts): int
    {
        $rows = $alerts->levels();
        if ($rows === []) {
            $this->line('No alerts. Add one: php artisan lab:alert add --budget="Charlotte quality" --percent=80 --by=owner');

            return self::SUCCESS;
        }
        $this->table(['id', 'watches', 'level', 'fires at', 'spent', 'period', 'fired this period', 'added by'], array_map(static fn (array $a): array => [
            $a['id'], $a['budget'] === null ? 'total lab spend' : 'budget "'.$a['budget'].'"',
            $a['mode'] === 'percent' ? $a['threshold'].'%' : sprintf('$%.2f', $a['threshold']),
            $a['limit_usd'] === null ? '(budget archived)' : sprintf('$%.4f', $a['limit_usd']), sprintf('$%.4f', $a['spent_usd']),
            $a['period_label'], $a['fired_this_period'] ? 'yes, '.$a['fired_at'] : 'no', $a['created_by'].' ('.$a['created_via'].')',
        ], $rows));

        return self::SUCCESS;
    }

    private function firings(SpendAlerts $alerts): int
    {
        $this->table(['firing', 'alert', 'what', 'period', 'spent', 'level', 'fired', 'acknowledged'], array_map(static fn (array $f): array => [
            $f['id'], $f['alert_id'], SpendAlerts::describe($f), $f['period_key'], sprintf('$%.4f', $f['spent_usd']), sprintf('$%.4f', $f['limit_usd']),
            $f['fired_at'], $f['acknowledged_at'] === null ? 'no' : $f['acknowledged_at'].' by '.$f['acknowledged_by'],
        ], $alerts->firings()));

        return self::SUCCESS;
    }

    private function add(SpendAlerts $alerts, LabBudgets $budgets): int
    {
        $percent = $this->option('percent');
        $amount = $this->option('amount');
        if (($percent === null) === ($amount === null) || ! is_numeric($percent ?? $amount)) {
            throw new InvalidArgumentException('Give exactly one level: --percent=<n> or --amount=<USD>.');
        }
        $budgetId = null;
        if ($this->option('total')) {
            if ($this->option('budget') !== null) {
                throw new InvalidArgumentException('An alert watches a budget or total spend, not both.');
            }
        } else {
            $name = $this->option('budget') ?? throw new InvalidArgumentException('Name the budget (--budget=<name or id>) or pass --total.');
            $budgetId = ($budgets->find((string) $name) ?? throw new InvalidArgumentException("No budget \"{$name}\"."))['id'];
        }
        $id = $alerts->add($budgetId, $percent !== null ? 'percent' : 'amount', (float) ($percent ?? $amount), (string) $this->option('by'), 'cli',
            $budgetId === null ? (string) $this->option('period') : null, $this->option('note'));
        $this->info("Alert {$id} added. It shows on /spend, and in the \"Needs you?\" banner when it fires.");

        return self::SUCCESS;
    }

    private function remove(SpendAlerts $alerts): int
    {
        $alerts->remove((int) $this->argument('id'), (string) $this->option('by'), 'cli');
        $this->info('Removed (kept on record with who removed it).');

        return self::SUCCESS;
    }

    private function ack(SpendAlerts $alerts): int
    {
        $alerts->acknowledge((int) $this->argument('id'), (string) $this->option('by'));
        $this->info('Acknowledged: it leaves the "Needs you?" banner.');

        return self::SUCCESS;
    }
}
