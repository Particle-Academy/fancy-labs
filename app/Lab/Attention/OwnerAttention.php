<?php

declare(strict_types=1);

namespace App\Lab\Attention;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\KnownRed;
use App\Lab\Gc\StorageAttention;
use App\Lab\Judging\CalibrationOutcomes;
use App\Lab\Spend\SpendAttention;
use App\Lab\Spend\StreamTiming;
use App\Lab\Tests\LabTests;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Does anything in the lab need the owner? The answer behind the "Needs you?"
 * banner at the top of every page (owner, 2026-11-15: he could not tell
 * "whether he needs to do anything").
 *
 * Read from real state, one SOURCE at a time:
 *
 *  - tests:    a test an agent drafted and sent for approval (only a person
 *              approves; the Overseer has no tool for it);
 *  - judging:  a PAID judging run that stopped with nothing after it, which
 *              needs his approval to re-run; and a rejected API key, which needs
 *              a working key first;
 *  - release:  a run stuck "running" for hours, and a benchmark test whose
 *              latest run failed (a benchmark is certified whole, so one failed
 *              test blocks releasing every package it names). Known-red tests
 *              are excluded: they are expected to fail.
 *  - storage:  the lab's drive below the free-space guard (lab.gc), a storage
 *              sweep that failed a deletion or never finished, and a sweep
 *              overdue because the scheduler is not running (App\Lab\Gc\StorageAttention).
 *
 * A source that throws is reported as UNCHECKED, never as clear: the banner
 * then says it could not check, because "nothing needs you" from a check that
 * could not look is the most trusted wrong answer the page could give.
 */
final class OwnerAttention
{
    /** Plain names for the sources, as the banner says what it could not check. */
    public const SOURCES = [
        'tests' => 'tests awaiting approval',
        'judging' => 'paid judging runs',
        'release' => 'runs that block a release',
        'storage' => 'disk space and storage sweeps',
        'spend' => 'spend alerts',
    ];

    /** @var array<string, Closure(): list<array{kind:string, text:string, href:string}>> */
    private array $sources;

    /** @param array<string, Closure(): list<array{kind:string, text:string, href:string}>> $override a source replaced (tests) */
    public function __construct(array $override = [])
    {
        $this->sources = array_merge([
            'tests' => fn (): array => $this->tests(),
            'judging' => fn (): array => $this->judging(),
            'release' => fn (): array => $this->release(),
            'storage' => fn (): array => app(StorageAttention::class)->items(),
            // A spend alert that fired and nobody has acknowledged (App\Lab\Spend).
            'spend' => fn (): array => app(SpendAttention::class)->items(),
        ], $override);
    }

    /**
     * @return array{state: 'clear'|'needs'|'unknown', sentence: string, items: list<array{kind:string, text:string, href:string}>, unchecked: list<string>}
     */
    public function present(): array
    {
        $items = [];
        $unchecked = [];
        foreach ($this->sources as $key => $source) {
            try {
                array_push($items, ...$source());
            } catch (Throwable $e) {
                report($e);
                $unchecked[] = self::SOURCES[$key] ?? $key;
            }
        }

        $couldnt = $unchecked === [] ? '' : "Couldn't check ".self::join($unchecked).'.';
        if ($items !== []) {
            $more = count($items) > 1 ? ' (and '.(count($items) - 1).' more below)' : '';
            $sentence = 'You need to: '.$items[0]['text'].$more.'.'.($couldnt === '' ? '' : ' '.$couldnt);

            return ['state' => 'needs', 'sentence' => $sentence, 'items' => $items, 'unchecked' => $unchecked];
        }
        if ($unchecked !== []) {
            return ['state' => 'unknown', 'sentence' => $couldnt.' The rest needs nothing from you, but this part is unknown, not clear.', 'items' => [], 'unchecked' => $unchecked];
        }

        return ['state' => 'clear', 'sentence' => 'Nothing needs you here.', 'items' => [], 'unchecked' => []];
    }

    /** @return list<array{kind:string, text:string, href:string}> */
    private function tests(): array
    {
        return DB::table('lab_tests')->where('status', LabTests::STATUS_AWAITING)->orderBy('approval_requested_at')->get(['id', 'title'])
            ->map(static fn (object $t): array => ['kind' => 'tests', 'text' => "approve or reject the test \"{$t->title}\"", 'href' => '/tests/'.$t->id])->all();
    }

    /** @return list<array{kind:string, text:string, href:string}> */
    private function judging(): array
    {
        $cals = DB::table('judging_calibrations')->orderBy('id')->get(['id', 'state', 'gateway', 'judges', 'criteria', 'cap_usd', 'selection', 'resumes_id'])
            ->map(static fn (object $c): array => ['id' => (int) $c->id, 'state' => $c->state, 'gateway' => $c->gateway,
                'judges' => array_column((array) json_decode((string) $c->judges, true), 'model', 'id'),
                'criteria' => json_decode((string) $c->criteria, true), 'cap_usd' => $c->cap_usd === null ? null : (float) $c->cap_usd, 'spent_usd' => 0.0,
                'selection' => json_decode((string) $c->selection, true), 'resumes_id' => $c->resumes_id === null ? null : (int) $c->resumes_id])->all();

        $items = [];
        foreach (CalibrationOutcomes::read($cals, []) as $id => $o) {
            if ($o['needs_owner'] !== null) {
                $items[] = ['kind' => $o['needs_owner']['kind'], 'text' => lcfirst($o['needs_owner']['action']), 'href' => '/judging#calibration-'.$id];
            }
        }

        // A paid scoring pass outside any calibration that stopped, with no later pass on its point.
        $passes = DB::table('judging_passes')->whereNull('calibration_id')->where('gateway', 'harness')->where('state', 'like', 'stopped%')->get(['id', 'point_id', 'state']);
        foreach ($passes as $p) {
            if (DB::table('judging_passes')->where('point_id', $p->point_id)->where('id', '>', $p->id)->exists()) {
                continue;
            }
            $items[] = $p->state === 'stopped_auth'
                ? ['kind' => 'credentials', 'text' => "fix the judges' API key, then approve a retry of scoring pass {$p->id}", 'href' => '/judging/points/'.$p->point_id]
                : ['kind' => 'paid', 'text' => "approve a re-run of the stopped scoring pass {$p->id}", 'href' => '/judging/points/'.$p->point_id];
        }

        return $items;
    }

    /** @return list<array{kind:string, text:string, href:string}> */
    private function release(): array
    {
        $items = [];
        $hours = (float) config('lab.attention.stale_run_hours', 3);
        $stale = DB::table('lab_runs')->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')->where('lab_runs.state', 'running')
            ->where('lab_runs.started_at', '<', now()->subSeconds(StreamTiming::staleAfterSeconds($hours)))->orderBy('lab_runs.id')
            ->get(['lab_runs.id', 'lab_runs.started_at', 'lab_tests.title']);
        foreach ($stale as $r) {
            $for = (int) floor(Carbon::parse($r->started_at)->diffInMinutes(now(), true) / 60);
            $items[] = ['kind' => 'release', 'text' => "check run {$r->id} of \"{$r->title}\": it has been running for {$for} hours, so it is probably stuck (cancel it from its page)", 'href' => '/runs/'.$r->id];
        }

        // Only a benchmark that NAMES a package can block a release: certification
        // reaches a benchmark through the packages it declares. The kit-site
        // benchmarks name none, and listing their 19 red briefs as release
        // blockers buried the one real item under noise.
        $packages = [];
        foreach ((new Benchmarks)->all() as $b) {
            if ($b['packages'] === []) {
                continue;
            }
            foreach ($b['tests'] as $testId) {
                $packages[$testId] = array_merge($packages[$testId] ?? [], $b['packages']);
            }
        }
        $knownRed = new KnownRed;
        foreach ($packages as $testId => $names) {
            $test = DB::table('lab_tests')->where('id', $testId)->first(['id', 'title', 'digest', 'status']);
            if ($test === null || $test->status !== LabTests::STATUS_APPROVED || $knownRed->find((int) $testId) !== null) {
                continue;
            }
            $run = DB::table('lab_runs')->where(['test_id' => $testId, 'digest' => $test->digest, 'state' => 'done'])->orderByDesc('id')->value('id');
            if ($run === null || ! DB::table('lab_lanes')->where('run_id', $run)->where('status', 'failed')->exists()) {
                continue;
            }
            $names = array_values(array_unique($names));
            $items[] = ['kind' => 'release', 'text' => "look at the test \"{$test->title}\": its latest run failed, which blocks releasing ".self::join($names), 'href' => '/tests/'.$testId];
        }

        return $items;
    }

    /** @param list<string> $words */
    private static function join(array $words): string
    {
        return count($words) <= 1 ? implode('', $words) : implode(', ', array_slice($words, 0, -1)).' and '.end($words);
    }
}
