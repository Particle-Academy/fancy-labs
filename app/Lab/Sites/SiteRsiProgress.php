<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Jobs\AdvanceSiteRsiJob;
use Illuminate\Support\Facades\DB;

/** Called by the ordinary run queue, including cancellation and failed lanes. */
final class SiteRsiProgress
{
    public static function settled(int $runId): void
    {
        $pass = DB::table('site_rsi_runs as rr')->join('site_rsi_passes as p', 'p.id', '=', 'rr.pass_id')
            ->join('site_rsi_sessions as s', 's.id', '=', 'p.session_id')->where('rr.run_id', $runId)
            ->where('p.state', 'running')->where('s.state', 'active')->first(['p.id', 's.id as session_id']);
        if ($pass === null || DB::table('site_rsi_runs as rr')->join('lab_runs as r', 'r.id', '=', 'rr.run_id')
            ->where('rr.pass_id', $pass->id)->where('r.state', 'running')->exists()) {
            return;
        }
        AdvanceSiteRsiJob::dispatch($pass->session_id);
    }
}
