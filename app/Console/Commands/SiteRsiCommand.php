<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AdvanceSiteRsiJob;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteRsi;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Start once, inspect freely, and explicitly acknowledge installed package transitions. */
final class SiteRsiCommand extends Command
{
    protected $signature = 'sites:rsi {action=status : start, status, advance, trial, reverted, stop}
        {--proof= : Passed reviewer proof run for start}
        {--model= : Builder model for start}
        {--session= : Existing RSI session UUID}';

    protected $description = 'Operate the website RSI ledger through normal runs (0 complete, 1 failed, 2 pending/invalid)';

    public function handle(SiteRsi $rsi): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['start', 'status', 'advance', 'trial', 'reverted', 'stop'], true)) {
            $this->error('Unknown RSI action.');

            return 2;
        }
        try {
            if ($action === 'start') {
                $proof = (string) $this->option('proof');
                $model = (string) ($this->option('model') ?: config('lab.model'));
                if (! ctype_digit($proof) || (int) $proof < 1 || (string) (int) $proof !== $proof) {
                    $this->error('Start requires a positive --proof run ID.');

                    return 2;
                }
                $session = $rsi->start((int) $proof, $model);
            } else {
                $id = (string) $this->option('session');
                if (! Str::isUuid($id)) {
                    $this->error('This action requires --session=UUID.');

                    return 2;
                }
                $session = $rsi->find($id);
                $session = match ($action) {
                    'trial' => $rsi->trial($session['accepted_pass_id']),
                    'reverted' => $rsi->reverted($id),
                    'stop' => $rsi->halt($id),
                    default => $session,
                };
                if ($action === 'advance') {
                    AdvanceSiteRsiJob::dispatch($id);
                    $session = $rsi->find($id);
                }
            }
        } catch (SiteRefused|SiteBudgetRefused $error) {
            $this->error($error instanceof SiteRefused ? $error->reason : $error->code());

            return self::FAILURE;
        }
        $this->line(json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->line('/sites/rsi/'.$session['id']);

        return match ($session['state']) {
            'complete' => self::SUCCESS,
            'failed', 'stopped' => self::FAILURE,
            default => 2,
        };
    }
}
