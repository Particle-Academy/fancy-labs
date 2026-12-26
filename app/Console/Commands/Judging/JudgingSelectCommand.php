<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Calibration\CalibrationRunner;
use RuntimeException;

final class JudgingSelectCommand extends JudgingCommand
{
    protected $signature = 'judging:select {calibration : a calibration id}
        {--recompute : recompute metrics and selection from the stored scores first (zero paid)}';

    protected $description = 'Print a calibration\'s per-criterion metrics and the cheapest judge clearing every threshold (0 ok, 2 unknown)';

    public function handle(CalibrationRunner $runner): int
    {
        try {
            $cal = $this->option('recompute') ? $runner->recompute((int) $this->argument('calibration')) : $runner->get((int) $this->argument('calibration'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $t = $cal['thresholds'];
        $this->line(sprintf('Thresholds: agreement >= %s, repeat SD <= %s, detection >= %s, false drops <= %s', $t['agreement'], $t['repeat_sd'], $t['detection'], $t['false_drop']));
        foreach ($cal['metrics'] ?? [] as $judge => $byC) {
            if (str_starts_with((string) $judge, '_')) {
                continue;
            }
            foreach ($byC as $c => $m) {
                $this->line(sprintf('  %-12s %-4s kappa %-7s raw exact %-7s within-step %-7s sd %-7s detect %-7s (n=%d) false %-7s (n=%d) $%s/call', $judge, $c,
                    self::f($m['agreement']), self::f($m['raw_exact'] ?? null), self::f($m['raw_within_step'] ?? null), self::f($m['repeat_sd']),
                    self::f($m['detection']), $m['detection_n'], self::f($m['false_drop']), $m['false_drop_n'], self::f($m['cost_usd_per_call'])));
            }
        }
        foreach ($cal['metrics']['_panel'] ?? [] as $c => $p) {
            $this->line(sprintf('  panel %-4s alpha %-7s raw pairwise exact %-7s (%d units; %s)', $c, self::f($p['alpha']), self::f($p['raw_pairwise_exact']), $p['units'], $p['statistic']));
        }
        $this->line('Selection:');
        foreach ($cal['selection'] ?? [] as $c => $s) {
            $this->line(sprintf('  %-4s %s', $c, $s['selected'] === null ? 'none: '.$s['note'] : "{$s['selected']} (\${$s['cost_usd_per_call']}/call, noise floor {$s['noise_floor']})"));
        }

        return self::SUCCESS;
    }

    private static function f(mixed $v): string
    {
        return $v === null ? '-' : (string) $v;
    }
}
