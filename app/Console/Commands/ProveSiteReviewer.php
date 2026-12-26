<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\SiteReviewerProof;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class ProveSiteReviewer extends Command
{
    protected $signature = 'sites:prove-reviewer {--run= : inspect a previously queued proof run} {--repeat=3 : premium repeats, 3 to 10}';

    protected $description = 'Queue or inspect reviewer calibration through normal lanes (0 proven, 1 failed, 2 pending/invalid)';

    public function handle(SiteReviewerProof $proof): int
    {
        $run = $this->option('run');
        if ($run === null) {
            $repeat = (string) $this->option('repeat');
            if (! ctype_digit($repeat) || (int) $repeat < 3 || (int) $repeat > 10) {
                $this->error('Premium repeat count must be between 3 and 10.');

                return 2;
            }
            try {
                $queued = $proof->queue((int) $repeat);
            } catch (InvalidArgumentException $error) {
                $this->error($error->getMessage());

                return 2;
            }
            $this->line('Queued normal run '.$queued['id'].' at '.$queued['url'].'. No reviewer proof has passed yet.');
            $this->line('Inspect after the queue settles: php artisan sites:prove-reviewer --run='.$queued['id']);

            return 2;
        }
        if (! ctype_digit((string) $run) || (int) $run < 1) {
            $this->error('Run must be a positive integer.');

            return 2;
        }
        $result = $proof->inspect((int) $run);
        foreach ($result['checks'] as $name => $check) {
            $this->line(($check['ok'] ? 'PASS ' : 'OPEN ').$name.': '.$check['why']);
        }
        $this->line('Reviewer proof: '.$result['state'].'.');

        return match ($result['state']) {
            'passed' => self::SUCCESS,
            'pending' => 2,
            default => self::FAILURE,
        };
    }
}
