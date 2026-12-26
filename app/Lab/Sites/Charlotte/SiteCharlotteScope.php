<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\SiteBudgetAccount;
use App\Lab\Sites\SiteRefused;
use App\Lab\Tests\LabTest;
use Closure;
use Illuminate\Support\Facades\DB;

/** Host-owned scope, bounded to one lane turn and always cleared afterwards. */
final class SiteCharlotteScope
{
    private ?int $lane = null;

    private ?SiteBudgetAccount $budget = null;

    private ?RunLog $log = null;

    public function within(int $lane, SiteBudgetAccount $budget, Closure $work, ?RunLog $log = null): mixed
    {
        if ($this->lane !== null || $lane < 1) {
            throw new SiteRefused('charlotte_scope_invalid');
        }
        $this->lane = $lane;
        $this->budget = $budget;
        $this->log = $log;
        try {
            return $work();
        } finally {
            $this->lane = null;
            $this->budget = null;
            $this->log = null;
        }
    }

    public function log(): ?RunLog
    {
        return $this->log;
    }

    public function lane(): int
    {
        return $this->lane ?? throw new SiteRefused('charlotte_scope_missing');
    }

    public function budget(): SiteBudgetAccount
    {
        return $this->budget ?? throw new SiteRefused('charlotte_scope_missing');
    }

    public function page(string $tenant, string $page): int
    {
        $lane = $this->lane();
        if ($tenant !== 'flabs' || $page !== 'lane-'.$lane) {
            throw new SiteRefused('charlotte_scope_invalid');
        }

        return $lane;
    }

    public function linkOrigins(): array
    {
        $runId = DB::table('lab_lanes')->where('id', $this->lane())->value('run_id');
        $testId = (int) DB::table('lab_runs')->where('id', $runId)->value('test_id');
        $test = LabRuns::assertRunnable($testId);

        return SiteCharlotteBrief::origins(LabTest::fromRow($test));
    }
}
