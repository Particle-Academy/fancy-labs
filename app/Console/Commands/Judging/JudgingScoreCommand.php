<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Scoring\PanelRunner;
use App\Lab\Sites\SiteBudgetRefused;
use RuntimeException;

final class JudgingScoreCommand extends JudgingCommand
{
    protected $signature = 'judging:score {point : a scoring point id}
        {--panel=default : a named panel (config judging.panels)}
        {--judges= : or a comma list of judge ids}
        {--allow-builder-family : keep judges from the builder\'s model family}
        {--variants= : comma list (default: all)}
        {--rubric-version= : rubric version (default: the rubric\'s default)}
        {--repeats= : repeats per judge (default config judging.repeats.score)}
        {--target-round= : score against T_r (default: the point\'s own round)}
        {--gateway=recorded : recorded (free) or harness (PAID)}
        {--recording= : the recording file, for the recorded gateway}
        {--approval= : PAID: the owner\'s ForceTheQuestion id (q_...)}
        {--answer= : PAID: the owner\'s inbox answer id (msg_...)}
        {--cap= : PAID: USD cap for this pass}';

    protected $description = 'Score a point with the judge panel: rubric variants x judges x repeats, logged, aggregated (0 DONE, 1 not DONE, 2 refused)';

    public function handle(ScoringPoints $points, PanelRunner $runner): int
    {
        try {
            $point = $points->get((int) $this->argument('point'));
            $panel = $this->panel($this->option('panel'), $this->option('judges'), $point['builder_model'], (bool) $this->option('allow-builder-family'));
            $o = ['panel' => $panel, 'gateway' => $this->gateway($this->option('gateway'), $this->option('recording')),
                'approval' => $this->option('approval'), 'answer' => $this->option('answer'), 'cap' => $this->cap()];
            if ($this->option('variants')) {
                $o['variants'] = self::list($this->option('variants'));
            }
            if ($this->option('repeats') !== null) {
                $o['repeats'] = (int) $this->option('repeats');
            }
            if ($this->option('rubric-version')) {
                $o['rubric_version'] = (int) $this->option('rubric-version');
            }
            if ($this->option('target-round') !== null) {
                $o['target_round'] = (int) $this->option('target-round');
            }
            $run = $runner->run($point['id'], $o);
        } catch (SiteBudgetRefused $e) {
            $this->error('Refused by the spend ledger: '.$e->getMessage());

            return 2;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line("Pass {$run['pass_id']}: {$run['calls']} call(s), state {$run['state']}, estimated up to \${$run['estimate_usd']}, spent \${$run['spent_usd']}");
        $this->printResult($run['result']);

        return $run['result']['verdict'] === 'DONE' && $run['state'] === 'finished' ? self::SUCCESS : self::FAILURE;
    }
}
