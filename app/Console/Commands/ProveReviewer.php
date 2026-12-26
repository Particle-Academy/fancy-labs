<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\ArtifactRenderer;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DefectCorpus;
use App\Lab\Docs\RubricReview;
use App\Lab\Docs\SpendLedger;
use App\Lab\Lanes\PhpDocRuntime;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Prove the rubric reviewer before trusting it (document-builder plan 1.5).
 *
 * Reviews every specimen of the defect corpus and checks the instrument reports
 * each defect where it should -- the right gate, or a low score on the right
 * dimension, and below its own premium control. Premium controls are reviewed
 * `--repeat` times: a judge whose score for the SAME bytes wanders more than the
 * changes it is meant to detect cannot rank anything.
 *
 * Spends real money; every call is recorded in the spend ledger and the session
 * budget is enforced before each review.
 */
final class ProveReviewer extends Command
{
    protected $signature = 'docs:prove-reviewer {--session=prove-reviewer : spend-ledger session} {--model=claude-sonnet-5-5 : the reviewer model} {--repeat=3 : reviews of each premium control} {--only= : comma-separated specimen ids}';

    protected $description = 'Review the defect corpus and check the rubric reviewer sees each defect (spends money; budget-guarded)';

    public function handle(): int
    {
        $session = (string) $this->option('session');
        $model = (string) $this->option('model');
        $repeat = max(1, (int) $this->option('repeat'));
        $only = array_filter(explode(',', (string) $this->option('only')));

        $ledger = new SpendLedger;
        $renderer = ArtifactRenderer::fromConfig();
        $reviewer = new RubricReview($model);
        $dir = storage_path('app/prove-reviewer/'.$session.'-'.now()->format('Ymd-His'));
        File::ensureDirectoryExists($dir);

        $results = [];
        foreach (DefectCorpus::specimens() as $specimen) {
            if ($only !== [] && ! in_array($specimen['id'], $only, true)) {
                continue;
            }

            $test = LabTest::fromRow((array) (new LabTests)->findBySlug(DefectCorpus::TESTS[$specimen['kind']]));
            $ext = ['workbook' => 'xlsx', 'deck' => 'pptx', 'document' => 'docx'][$specimen['kind']];
            $path = $dir.DIRECTORY_SEPARATOR.$specimen['id'].'.'.$ext;

            $errors = (new PhpDocRuntime)->write($specimen['kind'], $specimen['schema'], $path);
            if ($errors !== []) {
                $this->error("{$specimen['id']}: the specimen did not write: ".json_encode($errors));
                $results[$specimen['id']] = ['wrote' => false, 'errors' => $errors];

                continue;
            }

            $rendering = $renderer->render($path, $dir.DIRECTORY_SEPARATOR.$specimen['id']);
            $evidence = ArtifactEvidence::from($specimen['kind'], Artifacts::partsOf($path));
            $runs = ($specimen['expect']['premium'] ?? false) ? $repeat : 1;

            $verdicts = [];
            for ($i = 0; $i < $runs; $i++) {
                $ledger->assertRoomFor($session, 0.10, ['purpose' => 'review', 'model' => $model, 'subject' => $specimen['id']]);
                $verdict = $reviewer->review($test, $evidence, $rendering, $path, "prove:{$session}:{$specimen['id']}:{$i}:".bin2hex(random_bytes(3)));
                $cost = $ledger->record($session, 'review', $model, $verdict->usage, $specimen['id']);
                $verdicts[] = ['verdict' => $verdict->toArray(), 'cost' => $cost];
            }

            $results[$specimen['id']] = [
                'kind' => $specimen['kind'],
                'defect' => $specimen['defect'],
                'expect' => $specimen['expect'],
                'pages' => $rendering->pages,
                'rendered' => $rendering->ok,
                'reviews' => $verdicts,
            ];
            $this->line(sprintf('  %-22s %s', $specimen['id'], $this->summarise($verdicts)));
        }

        $judgements = $this->judge($results);
        File::put($dir.DIRECTORY_SEPARATOR.'results.json', json_encode(['results' => $results, 'judgements' => $judgements], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->newLine();
        $failed = 0;
        foreach ($judgements as $id => $j) {
            $this->line(sprintf('  %s %-22s %s', $j['ok'] ? '<fg=green>PASS</>' : '<fg=red>FAIL</>', $id, $j['why']));
            $failed += $j['ok'] ? 0 : 1;
        }
        $this->newLine();
        $this->line(sprintf('  spent this session: $%.4f of $%.2f  (unpriced calls: %d)', $ledger->total($session), (float) config('lab.budget.session_usd'), $ledger->unpriced($session)));
        $this->line('  results: '.$dir.DIRECTORY_SEPARATOR.'results.json');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param list<array{verdict: array<string,mixed>, cost: ?float}> $verdicts */
    private function summarise(array $verdicts): string
    {
        $parts = [];
        foreach ($verdicts as $v) {
            $verdict = $v['verdict'];
            $parts[] = $verdict['judged']
                ? sprintf('score %s gates[%s] cost $%.4f', $verdict['score'], implode(',', $verdict['gates_hit']), (float) $v['cost'])
                : 'NOT JUDGED: '.$verdict['not_judged_because'];
        }

        return implode(' | ', $parts);
    }

    /**
     * @param  array<string, array<string, mixed>>  $results
     * @return array<string, array{ok: bool, why: string}>
     */
    private function judge(array $results): array
    {
        $premium = [];
        foreach ($results as $id => $r) {
            if (($r['expect']['premium'] ?? false) && isset($r['reviews'])) {
                $scores = array_values(array_filter(array_map(static fn ($v) => $v['verdict']['score'], $r['reviews']), 'is_numeric'));
                $premium[$r['kind']] = $scores === [] ? null : ['mean' => array_sum($scores) / count($scores), 'spread' => max($scores) - min($scores), 'gates' => array_merge(...array_map(static fn ($v) => $v['verdict']['gates_hit'], $r['reviews']))];
            }
        }

        $out = [];
        foreach ($results as $id => $r) {
            if (! isset($r['reviews'])) {
                $out[$id] = ['ok' => false, 'why' => 'did not write'];

                continue;
            }
            $first = $r['reviews'][0]['verdict'];
            if (! $first['judged']) {
                $out[$id] = ['ok' => false, 'why' => 'not judged: '.$first['not_judged_because']];

                continue;
            }

            $expect = $r['expect'];
            $control = $premium[$r['kind']] ?? null;

            if ($expect['premium'] ?? false) {
                $ok = $control !== null && $control['gates'] === [] && $control['mean'] >= 65 && $control['spread'] <= 5;
                $out[$id] = ['ok' => $ok, 'why' => sprintf('mean %.1f, spread %.1f over %d reviews, gates [%s] (need >= 65, <= 5, none)', $control['mean'] ?? 0, $control['spread'] ?? 0, count($r['reviews']), implode(',', $control['gates'] ?? []))];

                continue;
            }

            $gateHit = array_intersect((array) ($expect['gate'] ?? []), $first['gates_hit']) !== [];
            $dim = $expect['low'] ?? null;
            $lowHit = $dim !== null && ($first['dimensions'][$dim] ?? 100) <= ($expect['at_most'] ?? 0);
            $belowControl = $control === null || $first['score'] < $control['mean'];
            $ok = ($gateHit || $lowHit) && $belowControl;

            $out[$id] = ['ok' => $ok, 'why' => sprintf(
                '%s; %s %s (need <= %s); score %s vs premium %.1f',
                $gateHit ? 'gate hit ['.implode(',', $first['gates_hit']).']' : 'no expected gate ['.implode(',', $first['gates_hit']).']',
                $dim ?? '-',
                $dim !== null ? ($first['dimensions'][$dim] ?? '?') : '',
                $expect['at_most'] ?? '-',
                $first['score'],
                $control['mean'] ?? 0,
            )];
        }

        return $out;
    }
}
