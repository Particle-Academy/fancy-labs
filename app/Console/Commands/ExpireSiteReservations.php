<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ExpireSiteReservations extends Command
{
    protected $signature = 'sites:budget-expire {--limit=100 : Maximum sessions to reconcile, from 1 to 100}';

    protected $description = 'Charge expired site reservations at their reserved maximum without running models';

    public function handle(): int
    {
        $limit = (string) $this->option('limit');
        if (! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100 || (string) (int) $limit !== $limit) {
            return 2;
        }
        $sessions = DB::table('site_budget_calls')->whereNull('actual_micros')
            ->where('created_at', '<=', now()->subSeconds(SiteSpendBudget::RESERVATION_TTL_SECONDS))
            ->select('session')->distinct()->orderBy('session')->limit((int) $limit)->pluck('session');
        $expired = 0;
        $failed = 0;
        foreach ($sessions as $session) {
            try {
                $row = DB::table('site_budget_calls')->where('session', $session)->first();
                if ($row === null) {
                    continue;
                }
                $expired += (new SiteSpendBudget($session, $row->subject, $row->model, $row->purpose))->expireReservations();
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }
        $this->line(json_encode(['sessions' => $sessions->count(), 'expired' => $expired, 'failed' => $failed], JSON_THROW_ON_ERROR));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
