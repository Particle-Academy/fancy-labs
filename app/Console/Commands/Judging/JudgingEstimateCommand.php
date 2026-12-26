<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Panel\CostProjection;
use App\Lab\Judging\Panel\HarnessJudgeGateway;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Scoring\PanelRunner;
use RuntimeException;

final class JudgingEstimateCommand extends JudgingCommand
{
    protected $signature = 'judging:estimate
        {--points= : comma list of point ids}
        {--judges= : comma list of judge ids}
        {--variants= : comma list (default: all)}
        {--repeats=3}
        {--criteria= : comma list of judged criteria (default: all)}
        {--rubric-version= : rubric version (default: the rubric\'s default)}
        {--project-from= : a finished calibration whose measured calls give the projection beside the worst case}';

    protected $description = 'Price a judging plan: worst case from the sourced prices, and a projection from measured calls. Renders every call; calls nothing (0 ok, 2 refused)';

    public function handle(PanelRunner $runner): int
    {
        $variants = $this->option('variants') ? self::list($this->option('variants')) : (array) config('judging.variants');
        $total = ['calls' => 0, 'usd' => 0.0, 'projected' => 0.0];
        try {
            $projection = $this->option('project-from') ? CostProjection::fromCalibration((int) $this->option('project-from')) : null;
            if ($projection !== null) {
                $this->line(sprintf('Projection learned from calibration %d (%d calls): %.0f tokens per image; mean output %s.', $projection->source, $projection->calls,
                    $projection->imageTokens, implode(', ', array_map(static fn ($m, $t) => "{$m} {$t}", array_keys($projection->outputTokens), $projection->outputTokens))));
            }
            foreach (self::list($this->option('judges')) as $id) {
                $judge = JudgeSpec::find($id);
                $calls = 0;
                $usd = 0.0;
                $projected = 0.0;
                foreach (array_map('intval', self::list($this->option('points'))) as $pid) {
                    $e = $runner->run($pid, ['judges' => [$judge], 'purpose' => 'calibrate', 'variants' => $variants, 'repeats' => (int) $this->option('repeats'),
                        'gateway' => new HarnessJudgeGateway, 'estimate_only' => true]
                        + ($this->option('criteria') ? ['criteria' => self::list($this->option('criteria'))] : [])
                        + ($this->option('rubric-version') ? ['rubric_version' => (int) $this->option('rubric-version')] : []));
                    $calls += $e['calls'];
                    $usd += $e['estimate_usd'];
                    foreach ($projection === null ? [] : $e['sizes'] as $size) {
                        $projected += $projection->usd($judge, $size['chars'], $size['images']);
                    }
                }
                $this->line(sprintf('  %-12s %-22s %5d calls  worst case $%.4f%s', $id, $judge->model, $calls, $usd,
                    $projection === null ? '' : sprintf('  projected $%.4f', $projected)));
                $total['calls'] += $calls;
                $total['usd'] += $usd;
                $total['projected'] += $projected;
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line(sprintf('Total: %d calls, worst case $%.4f%s (sites session cap $%.2f). Worst case = images at the model\'s image token bound and output at max_tokens.',
            $total['calls'], $total['usd'], $projection === null ? '' : sprintf(', projected $%.4f', $total['projected']), (float) config('lab.budget.sites.session_usd')));

        return self::SUCCESS;
    }
}
