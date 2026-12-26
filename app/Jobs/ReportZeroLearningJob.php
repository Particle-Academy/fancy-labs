<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Lab\Feedback\LabError;
use App\Lab\Feedback\ZeroLearningReporter;
use App\Lab\Lanes\LaneActivity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * File one lab error as a [0L] issue, off the lane's own job.
 *
 * Queued so a slow or unreachable GitHub never holds up the queue that just
 * failed, and ONE attempt: a retry of a job that filed the issue and then
 * failed to record it would file it twice.
 */
final class ReportZeroLearningJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly LabError $error) {}

    public function handle(ZeroLearningReporter $reporter): void
    {
        self::noteOnLane($this->error, $reporter->report($this->error));
    }

    /**
     * @param  array{outcome:string, issue_number:?int, issue_url:?string, notified:?array{ok:bool,message:string}, error:?string}  $result
     */
    public static function noteOnLane(LabError $error, array $result): void
    {
        $laneId = $error->context['lane_id'] ?? null;
        // Pressing the button again on a lane already filed adds nothing to the
        // issue, so it adds nothing to the lane either.
        if ($result['outcome'] === 'already' || ! is_int($laneId) || DB::table('lab_lanes')->where('id', $laneId)->doesntExist()) {
            return;
        }

        // On the lane's own record, so the person looking at the failed lane sees
        // that the lab reported itself -- and where, or why it could not.
        [$summary, $level] = match ($result['outcome']) {
            'unconfigured' => ['Recorded locally. No issue repository is configured.', 'info'],
            'filed' => ['Reported as [0L] #'.$result['issue_number'].': '.$result['issue_url'].' -- run /process-0l '.$result['issue_number'].' in the reviewer terminal to have it worked.', 'info'],
            'regressed' => ['Reported as a REGRESSION, [0L] #'.$result['issue_number'].': '.$result['issue_url'].' -- run /process-0l '.$result['issue_number'].' to have it worked.', 'bad'],
            'commented', 'counted' => ['Already reported as [0L] #'.$result['issue_number'].'; this occurrence was added there.', 'info'],
            'unfiled' => ['Could not file a [0L] issue ('.$result['error'].'). '.(($result['notified']['ok'] ?? false)
                ? 'The configured reviewer was sent the error directly.'
                : 'No notification was delivered: '.($result['notified']['message'] ?? 'No delivery result.')), 'bad'],
            default => ['Reporting this error failed: '.$result['error'], 'bad'],
        };

        try {
            LaneActivity::record($laneId, 'lane.0l', $summary, $result, $level);
        } catch (Throwable) {
            // The issue and the DM are the record; a lane note that cannot be
            // written is not worth failing the report over.
        }
    }
}
