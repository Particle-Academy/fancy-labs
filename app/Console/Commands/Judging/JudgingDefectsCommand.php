<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Calibration\DefectLibrary;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Points\ScoringPoints;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class JudgingDefectsCommand extends JudgingCommand
{
    protected $signature = 'judging:defects {brief : a -kit-v1 brief slug}
        {--defect=* : defect ids (default: all)}
        {--severity= : mild or severe (default: every severity the defect has)}
        {--by= : who is making them (recorded)}
        {--reason= : why (recorded)}
        {--collect : also collect a scoring point for each defect site (zero paid)}';

    protected $description = 'Apply seeded defects to a brief\'s reference site, as audited lab data (0 ok, 2 refused)';

    /**
     * A defect is judged against the CLEAN reference point of the same brief:
     * which gates it newly fails. A target already failing there is masked (the
     * defect cannot be shown to trip it), and any other newly failing gate makes
     * it impure. Without a clean reference point there is nothing to compare.
     */
    private function purity(array $d, array $point): void
    {
        $failing = static fn (array $gates): array => array_values(array_column(array_filter($gates, static fn ($g) => $g['status'] !== 'pass'), 'id'));
        $now = $failing($point['gates']);
        $refId = DB::table('judging_points')->where(['subject_kind' => 'reference', 'brief_slug' => $d['brief']])->orderByDesc('id')->value('id');
        if ($refId === null) {
            $this->warn("  point {$point['id']}: gates not passing: ".(implode(', ', $now) ?: 'none').'. No clean reference point to compare with: collect one (judging:collect --reference).');

            return;
        }
        $base = $failing(app(ScoringPoints::class)->get((int) $refId)['gates']);
        $new = array_values(array_diff($now, $base));
        $this->line("  point {$point['id']}: newly failing vs the clean reference: ".(implode(', ', $new) ?: 'none').' (reference point '.$refId.')');
        if ($d['target_kind'] === 'gate') {
            if (in_array($d['target_id'], $base, true)) {
                $this->warn("  MASKED: {$d['target_id']} already fails on the clean reference, so this defect cannot be shown to trip it");
            } elseif (! in_array($d['target_id'], $new, true)) {
                $this->warn("  UNDETECTED: {$d['target_id']} did not fail");
            }
            $others = array_values(array_diff($new, [$d['target_id']]));
            if ($others !== []) {
                $this->warn('  IMPURE: also newly failing '.implode(', ', $others));
            }
        } elseif ($new !== []) {
            $this->warn('  IMPURE: a criterion defect newly failed gate(s) '.implode(', ', $new));
        }
    }

    public function handle(): int
    {
        if (! $this->option('by') || ! $this->option('reason')) {
            $this->error('Refused: a seeded defect records who made it and why: --by= --reason=.');

            return 2;
        }
        $ids = $this->option('defect') ?: array_keys(DefectLibrary::DEFECTS);
        $sites = new DefectSites;
        $code = self::SUCCESS;
        try {
            foreach ($ids as $id) {
                $severities = $this->option('severity') ? [(string) $this->option('severity')] : (DefectLibrary::DEFECTS[$id]['severities'] ?? throw new RuntimeException("No defect {$id}."));
                foreach ($severities as $severity) {
                    $d = $sites->create((string) $this->argument('brief'), $id, $severity, (string) $this->option('by'), (string) $this->option('reason'));
                    $this->line("defect site {$d['id']}: {$id} {$severity} -> {$d['target_kind']} {$d['target_id']}  ".count($d['change']['edits']).' edit(s)');
                    if ($this->option('collect')) {
                        $this->purity($d, app(ScoringPoints::class)->create($d['brief'], $d['site'], ['kind' => 'defect', 'defect_site_id' => $d['id']]));
                    }
                }
            }
            if ($ids === array_keys(DefectLibrary::DEFECTS)) {
                foreach (DefectLibrary::UNSUPPORTED as $target => $why) {
                    $this->line("  no defect for {$target}: {$why}");
                }
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            $code = 2;
        }

        return $code;
    }
}
