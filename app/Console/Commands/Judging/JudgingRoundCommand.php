<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\RoundScorer;
use App\Lab\Sites\SiteBudgetRefused;
use RuntimeException;

final class JudgingRoundCommand extends JudgingCommand
{
    protected $signature = 'judging:round {lane} {round : 1 or 2}
        {--panel=default} {--judges=} {--allow-builder-family}
        {--variants=} {--repeats= : at least 2 (default config judging.repeats.round)}
        {--gateway=recorded} {--recording=}
        {--approval= : PAID: owner approval for the round-r pass}
        {--answer=}
        {--cap=}
        {--approval-previous= : PAID: a second owner approval, for re-scoring round r-1 against T_r}
        {--answer-previous=}
        {--cap-previous=}';

    protected $description = 'Score a change-request round: both sites against T_r, then SAT, FIX, deltas, regressions, A, M and the verdict (0 TOWARD, 1 NEUTRAL/AWAY, 2 refused)';

    public function handle(RoundScorer $scorer, ScoringPoints $points): int
    {
        try {
            $lane = (int) $this->argument('lane');
            $round = (int) $this->argument('round');
            $builder = $points->forLane($lane, $round)['builder_model'] ?? null;
            $o = ['panel' => $this->panel($this->option('panel'), $this->option('judges'), $builder, (bool) $this->option('allow-builder-family')),
                'gateway' => $this->gateway($this->option('gateway'), $this->option('recording')),
                'approvals' => [
                    'current' => ['question' => $this->option('approval'), 'answer' => $this->option('answer'), 'cap' => $this->cap()],
                    'previous' => ['question' => $this->option('approval-previous'), 'answer' => $this->option('answer-previous'),
                        'cap' => is_numeric($this->option('cap-previous')) ? (float) $this->option('cap-previous') : null],
                ]];
            if ($this->option('repeats') !== null) {
                $o['repeats'] = (int) $this->option('repeats');
            }
            if ($this->option('variants')) {
                $o['variants'] = self::list($this->option('variants'));
            }
            $r = $scorer->score($lane, $round, $o);
        } catch (SiteBudgetRefused $e) {
            $this->error('Refused by the spend ledger: '.$e->getMessage());

            return 2;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line(sprintf('Round %d: SAT %s  FIX %s  A %.4f (round %d on T_%d: %.4f)  M %.4f  eps_M %s', $r['round'], var_export($r['sat'], true), var_export($r['fix_rate'], true),
            $r['a_current'], $r['round'] - 1, $r['round'], $r['a_previous_on_current_target'], $r['m'], var_export($r['eps_m'], true)));
        foreach ($r['deltas'] as $c => $d) {
            $this->line(sprintf('  %-4s %+.3f %-5s eps %.3f %s', $c, $d['delta'], $d['direction'], $d['eps'], $d['targeted'] ? 'targeted' : 'untargeted'));
        }
        $this->line('Regressions: gates ['.implode(', ', $r['regressions']['gates']).'] items ['.implode(', ', $r['regressions']['items']).'] criteria ['.implode(', ', $r['regressions']['criteria']).']');
        $this->line('Trajectory d: '.json_encode($r['trajectory']).($r['converging'] ? ' (converging)' : ''));
        $this->line('Verdict: '.$r['verdict'].($r['satisfied_with_regressions'] ? ' (satisfied with regressions)' : ''));

        return $r['verdict'] === 'TOWARD' ? self::SUCCESS : self::FAILURE;
    }
}
