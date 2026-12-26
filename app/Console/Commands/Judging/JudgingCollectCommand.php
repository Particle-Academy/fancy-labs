<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class JudgingCollectCommand extends JudgingCommand
{
    protected $signature = 'judging:collect
        {--brief= : the brief, with --reference}
        {--reference : collect the brief\'s committed reference site}
        {--defect= : collect a seeded-defect site by id}
        {--lane= : collect a lane\'s site}
        {--round=0 : the change-request round this lane site answers (0 = first DONE)}
        {--site= : a site.json path; default for a lane is its run directory\'s site.json}';

    protected $description = 'Serve a site on the golden kit host, inspect it and decide the 12 gates: a scoring point. Zero paid. (0 DONE, 1 not DONE, 2 refused)';

    public function handle(ScoringPoints $points): int
    {
        try {
            [$brief, $site, $subject] = $this->subject();
            $point = $points->create($brief, $site, $subject, fn (string $m) => $this->line('  '.$m));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line("Point {$point['id']}  {$point['kind']}  {$point['brief']}  round {$point['round']}  {$point['dir']}");
        $this->printGates($point['gates']);
        $failed = array_filter($point['items'], static fn ($i) => $i['p'] < 1.0);
        $this->line(count($point['items']).' executable item(s), '.count($failed).' failing'.($failed ? ': '.implode(', ', array_column($failed, 'id')) : ''));
        $done = GateEvaluator::allPass($point['gates']);
        $this->line($done ? 'DONE: every gate passed' : 'NOT DONE: a gate failed or was not measured');

        return $done ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{0:string, 1:array, 2:array} */
    private function subject(): array
    {
        if ($this->option('defect')) {
            $d = (new DefectSites)->get((int) $this->option('defect'));

            return [$d['brief'], $d['site'], ['kind' => 'defect', 'defect_site_id' => $d['id']]];
        }
        if ($this->option('reference')) {
            $brief = (string) $this->option('brief');

            return [$brief, KitReferenceSites::site(KitBriefs::find($brief)), ['kind' => 'reference']];
        }
        if ($this->option('lane')) {
            $lane = DB::table('lab_lanes')->find((int) $this->option('lane')) ?? throw new RuntimeException('No such lane.');
            $test = DB::table('lab_runs')->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')->where('lab_runs.id', $lane->run_id)->value('lab_tests.slug');
            if (! KitBriefs::isKitBrief($test)) {
                throw new RuntimeException("Lane {$lane->id} is not a kit-site brief.");
            }
            if (in_array($lane->status, ['queued', 'running'], true)) {
                throw new RuntimeException("Lane {$lane->id} is {$lane->status}: collect a site after its builder reports DONE.");
            }
            $path = $this->option('site') ?: ((json_decode((string) $lane->report, true)['run_dir'] ?? null) === null ? null : json_decode((string) $lane->report, true)['run_dir'].'/site.json');
            if ($path === null || ! is_file($path)) {
                throw new RuntimeException('No site.json for this lane: pass --site.');
            }
            $site = json_decode((string) file_get_contents($path), true) ?? throw new RuntimeException("{$path} is not JSON.");
            $site['forms'] = (object) ($site['forms'] ?? []);
            // The run served its images from media/ beside site.json; serve the same files again.
            $site['media'] = [];
            foreach (glob(dirname($path).'/media/*') ?: [] as $file) {
                $site['media'][basename($file)] = $file;
            }

            return [$test, $site, ['kind' => 'lane', 'lane_id' => (int) $lane->id, 'round' => (int) $this->option('round'),
                'builder_model' => ($lane->builder ?? 'model') === 'model' ? (string) $lane->model : null]];
        }

        throw new RuntimeException('Say what to collect: --reference --brief=, --defect=, or --lane=.');
    }
}
