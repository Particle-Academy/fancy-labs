<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Spend\LabBudgets;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The lab's named budgets, from the CLI; the Spend page (/spend) does the same.
 * Every change names who made it (--by), and the row records it.
 */
final class LabBudgetCommand extends Command
{
    protected $signature = 'lab:budget
        {action=list : list | add | cap | archive}
        {budget? : the budget name (add) or name/id (cap, archive)}
        {--cap= : the cap in USD}
        {--period=monthly : one_off | daily | monthly}
        {--labs= : comma list: sites, documents, flow, judging, tools}
        {--kinds= : comma list: charlotte, critic, document, deck, workbook, judging, calibration, flow, draft, ...}
        {--purposes= : comma list of ledger purposes, e.g. site_build,site_review}
        {--models= : comma list; a model matches when its id contains one, e.g. opus}
        {--approval= : the ForceTheQuestion id that set this budget (q_...)}
        {--note= : why it exists}
        {--by= : who is doing this: owner, or the agent\'s name (required for changes)}';

    protected $description = 'List, add, re-cap or archive the lab\'s spend budgets. A paid call that would take a matching budget past its cap is refused before it runs.';

    public function handle(LabBudgets $budgets): int
    {
        try {
            return match ($this->argument('action')) {
                'list' => $this->list($budgets),
                'add' => $this->add($budgets),
                'cap' => $this->recap($budgets),
                'archive' => $this->archive($budgets),
                default => throw new InvalidArgumentException('The action is list, add, cap or archive.'),
            };
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function list(LabBudgets $budgets): int
    {
        $rows = $budgets->present();
        if ($rows === []) {
            $this->line('No budgets. Add one: php artisan lab:budget add "Charlotte quality" --cap=20 --period=monthly --kinds=charlotte --by=owner');

            return self::SUCCESS;
        }
        $this->table(['id', 'name', 'period', 'matches', 'spent', 'reserved', 'cap', 'used', 'by', 'state'], array_map(static fn (array $b): array => [
            $b['id'], $b['name'], $b['period'], self::describe($b['match']), sprintf('$%.4f', $b['spent_usd']), sprintf('$%.4f', $b['pending_usd']),
            sprintf('$%.2f', $b['cap_usd']), $b['used_percent'] === null ? '?' : $b['used_percent'].'%', $b['created_by'].' ('.$b['created_via'].')',
            $b['archived_at'] === null ? 'active' : 'archived by '.$b['archived_by'],
        ], $rows));

        return self::SUCCESS;
    }

    private function add(LabBudgets $budgets): int
    {
        $name = (string) $this->argument('budget');
        $cap = $this->option('cap');
        if (! is_numeric($cap)) {
            throw new InvalidArgumentException('A budget needs --cap=<USD>.');
        }
        $id = $budgets->add($name, (float) $cap, (string) $this->option('period'), [
            'labs' => self::list_($this->option('labs')), 'kinds' => self::list_($this->option('kinds')),
            'purposes' => self::list_($this->option('purposes')), 'models' => self::list_($this->option('models')),
        ], (string) $this->option('by'), 'cli', $this->option('approval'), $this->option('note'));
        $this->info("Budget {$id} \"{$name}\" added. It shows on /spend.");

        return self::SUCCESS;
    }

    private function recap(LabBudgets $budgets): int
    {
        $cap = $this->option('cap');
        if (! is_numeric($cap)) {
            throw new InvalidArgumentException('Give the new cap: --cap=<USD>.');
        }
        $budgets->setCap((string) $this->argument('budget'), (float) $cap, (string) $this->option('by'), 'cli');
        $this->info('Cap changed.');

        return self::SUCCESS;
    }

    private function archive(LabBudgets $budgets): int
    {
        $budgets->archive((string) $this->argument('budget'), (string) $this->option('by'), 'cli');
        $this->info('Archived: it no longer refuses calls, and its alerts stop firing.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private static function list_(mixed $value): array
    {
        return is_string($value) && $value !== '' ? array_map('trim', explode(',', $value)) : [];
    }

    public static function describe(array $match): string
    {
        $parts = [];
        foreach ($match as $key => $values) {
            if ($values !== []) {
                $parts[] = $key.'='.implode(',', $values);
            }
        }

        return $parts === [] ? 'every paid call' : implode(' ', $parts);
    }
}
