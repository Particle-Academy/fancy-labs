<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\CritiqueAb;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * A run's design-critique A/B on the CLI: the same `critique_ab` summary the
 * run page shows (App\Lab\Sites\CritiqueAb, via LabRuns::find), never a second
 * computation. How often Charlotte's one revision made a page WORSE, overall
 * and per arm (screenshot vs text only), and each revised lane's pair.
 *
 *   php artisan lab:critique-ab 612
 *   php artisan lab:critique-ab 612 --json
 */
final class LabCritiqueAbCommand extends Command
{
    protected $signature = 'lab:critique-ab
        {run : The run id}
        {--json : Print the summary as JSON, exactly as the run page receives it}';

    protected $description = 'Show how often Charlotte\'s design revision made a page worse, per A/B arm, for one run.';

    private const ARM_LABELS = ['screenshot' => 'with screenshot', 'text_only' => 'text only'];

    public function handle(): int
    {
        try {
            $run = (new LabRuns)->find((int) $this->argument('run'));
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $summary = $run['critique_ab'] ?? null;
        if ($this->option('json')) {
            $this->line((string) json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

            return self::SUCCESS;
        }
        if (! is_array($summary)) {
            $this->line('  no critique on this run');

            return self::SUCCESS;
        }
        $this->line(sprintf('  <options=bold>made worse: %d of %d judged</>  (%d improved, %d unchanged, %d revised but unjudged, %d revision failed; %d of %d lanes revised)',
            $summary['made_worse'], $summary['judged_pairs'], $summary['improved'], $summary['unchanged'], $summary['unjudged'],
            $summary['revision_failed'] ?? 0, $summary['revised'], $summary['lanes']));
        foreach (CritiqueAb::ARMS as $arm) {
            $row = $summary['arms'][$arm];
            $this->line(sprintf('    %-16s lanes %d  revised %d  judged %d  made worse %d  improved %d  mean delta %s',
                self::ARM_LABELS[$arm], $row['lanes'], $row['revised'], $row['judged_pairs'], $row['made_worse'], $row['improved'],
                $row['mean_delta'] === null ? 'n/a' : sprintf('%+.1f', $row['mean_delta'])));
        }
        foreach ($run['lanes'] as $lane) {
            $critique = $lane['report']['site']['critique'] ?? null;
            $ab = is_array($critique) ? ($critique['ab'] ?? null) : null;
            if (! is_array($ab)) {
                continue;
            }
            $this->line(sprintf('    lane %d  %s  %s', $lane['id'], self::ARM_LABELS[$critique['arm'] ?? ''] ?? 'arm unknown',
                ($ab['judged'] ?? false) === true
                    ? sprintf('before %.1f  after %.1f  delta %+.1f%s', $ab['before_score'], $ab['after_score'], $ab['delta'], ($ab['worse'] ?? false) ? '  WORSE' : '')
                    : 'not judged: '.($ab['reason'] ?? 'unknown')));
        }

        return self::SUCCESS;
    }
}
