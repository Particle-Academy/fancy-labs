<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Sites\SiteBudgetRefused;
use RuntimeException;

final class JudgingMatrixCommand extends JudgingCommand
{
    protected $signature = 'judging:matrix
        {--points= : comma list of reference and seeded-defect point ids (the run set)}
        {--judges= : comma list of candidate judges}
        {--reference= : comma list of reference-panel judges (default config judging.reference_panel)}
        {--variants= : comma list (default: all)}
        {--repeats=3}
        {--criteria= : comma list of judged criteria to calibrate (default: all)}
        {--rubric-version= : rubric version to calibrate (default: the rubric\'s default)}
        {--arm= : a declared A/B arm (e.g. v1): one approval may cover the distinct arms of one A/B}
        {--gateway=recorded} {--recording=}
        {--approval= : PAID: owner approval (one per calibration)} {--answer=} {--cap=}
        {--resume= : rerun a STOPPED approved calibration under its own approval and cap, with exactly its settings}
        {--allow-partial : a resume may start when spend so far + a projection from its measured costs fits the cap (the per-call cap still holds)}';

    protected $description = 'Run the variant matrix (judge x rubric variant x repeat) and the judge-selection report (0 done, 2 refused)';

    public function handle(CalibrationRunner $runner): int
    {
        try {
            $cal = $runner->run(array_map('intval', self::list($this->option('points'))), self::list($this->option('judges')),
                $this->option('reference') ? self::list($this->option('reference')) : (array) config('judging.reference_panel'),
                $this->option('variants') ? self::list($this->option('variants')) : (array) config('judging.variants'),
                (int) $this->option('repeats'), $this->gateway($this->option('gateway'), $this->option('recording')),
                ['question' => $this->option('approval'), 'answer' => $this->option('answer'), 'cap' => $this->cap()],
                $this->option('criteria') ? self::list($this->option('criteria')) : null,
                $this->option('resume') !== null ? (int) $this->option('resume') : null,
                (bool) $this->option('allow-partial'),
                $this->option('rubric-version') ? (int) $this->option('rubric-version') : null,
                $this->option('arm') ? (string) $this->option('arm') : null);
        } catch (SiteBudgetRefused $e) {
            $this->error('Refused by the spend ledger: '.$e->getMessage());

            return 2;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line("Calibration {$cal['id']}: {$cal['state']}");
        $this->call('judging:select', ['calibration' => $cal['id']]);

        return self::SUCCESS;
    }
}
