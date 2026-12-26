<?php

declare(strict_types=1);

namespace App\Lab\Judging;

/**
 * What each judge calibration came to, in one plain sentence, and whether the
 * owner has to do anything about it.
 *
 * Owner, 2026-11-15: he could not tell from the judging page what a card meant
 * or whether he needed to act, and "Stopped" on most of them read as something
 * still wrong. Most of those stops were the agent pausing a paid run to fix a
 * bug, then resuming it under the same approval: history, not a to-do. So a
 * card says WHY it ended (finished, budget reached, key rejected, stopped to fix
 * a problem) and what came after it.
 *
 * What came after a calibration:
 *  - the next calibration that RESUMES it, or resumes the same original it
 *    resumed (resumes_id), under the same approval; or
 *  - failing that, the next later calibration on the same criteria, which is a
 *    fresh run that replaced it.
 * A stop with nothing after it is the only kind that can need the owner, and
 * only when the calibration was paid (gateway `harness`): a re-run needs his
 * approval, and a rejected key also needs a working key.
 *
 * Pure: it reads the calibrations as JudgingPresenter shapes them.
 */
final class CalibrationOutcomes
{
    /**
     * @param  list<array<string,mixed>>  $calibrations  newest first or any order
     * @param  array<string,string>  $labels  criterion id => plain name
     * @return array<int, array{ended:string, ended_label:string, tone:string, followed_by:?int, resumed:bool, verdict:string, needs_owner:?array{kind:string, action:string}}>
     */
    public static function read(array $calibrations, array $labels): array
    {
        $out = [];
        foreach ($calibrations as $c) {
            $out[(int) $c['id']] = self::one($c, $calibrations, $labels);
        }

        return $out;
    }

    /**
     * The page's headline: the answer the calibrations have reached so far, and
     * whether anything is in progress.
     *
     * @param  list<array<string,mixed>>  $calibrations
     * @param  array<string,string>  $labels
     * @return array{answer:string, running:list<int>, activity:string}
     */
    public static function summary(array $calibrations, array $labels): array
    {
        $running = [];
        $adopted = [];
        $finished = false;
        usort($calibrations, static fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        foreach ($calibrations as $c) {
            if ($c['state'] === 'running') {
                $running[] = (int) $c['id'];
            }
            if ($c['state'] !== 'finished') {
                continue;
            }
            $finished = true;
            // The newest finished calibration decides each criterion it covered.
            foreach ($c['selection'] ?? [] as $crit => $s) {
                if (($s['selected'] ?? null) !== null) {
                    $adopted[$crit] = self::judgeName((string) $s['selected']);
                } else {
                    unset($adopted[$crit]);
                }
            }
        }

        if ($adopted !== []) {
            $parts = [];
            foreach ($adopted as $crit => $judge) {
                $parts[] = "{$judge} scores ".self::criterion((string) $crit, $labels);
            }
            $answer = 'Current answer: '.implode('; ', $parts).'; the reference panel scores everything else.';
        } else {
            $answer = 'Current answer: the reference panel scores everything; '.($finished ? 'no cheaper judge passed yet.' : 'no calibration has finished yet.');
        }

        $activity = match (count($running)) {
            0 => 'No calibration is running; this is history.',
            1 => "Calibration {$running[0]} is running now.",
            default => 'Calibrations '.implode(', ', $running).' are running now.',
        };

        return ['answer' => $answer, 'running' => $running, 'activity' => $activity];
    }

    /** `haiku-5-5` => `Haiku 5.5`: the judge as a person would say it. */
    public static function judgeName(string $id): string
    {
        $parts = explode('-', $id);
        $name = [];
        $version = [];
        foreach ($parts as $p) {
            if (ctype_digit($p)) {
                $version[] = $p;
            } else {
                $name[] = ucfirst($p);
            }
        }

        return trim(implode(' ', $name).($version === [] ? '' : ' '.implode('.', $version)));
    }

    /** @param array<string,string> $labels */
    private static function criterion(string $id, array $labels): string
    {
        return $labels[$id] ?? $id;
    }

    /**
     * @param  array<string,mixed>  $c
     * @param  list<array<string,mixed>>  $all
     * @param  array<string,string>  $labels
     */
    private static function one(array $c, array $all, array $labels): array
    {
        $id = (int) $c['id'];
        $state = (string) $c['state'];
        [$followedBy, $resumed] = self::after($c, $all);
        $paid = ($c['gateway'] ?? null) === 'harness';
        $money = static fn (?float $n): string => $n === null ? '-' : '$'.(floor($n) == $n ? number_format($n, 0) : number_format($n, 2));
        $cost = $c['cap_usd'] === null ? '' : ' Cost '.$money((float) $c['spent_usd']).' of '.$money((float) $c['cap_usd']).'.';
        $needs = null;

        switch (true) {
            case $state === 'running':
                $ended = 'running';
                $label = 'Running';
                $tone = 'blue';
                $verdict = 'Running now.'.($c['cap_usd'] === null ? '' : ' Spent '.$money((float) $c['spent_usd']).' of '.$money((float) $c['cap_usd']).' so far.');
                break;

            case $state === 'finished':
                $ended = 'finished';
                $label = 'Finished';
                $tone = 'green';
                $verdict = 'Finished.'.$cost.' Result: '.self::result($c, $labels).'. Nothing to do.';
                break;

            case $state === 'stopped_auth':
                $ended = 'key';
                $label = 'Key rejected';
                $provider = self::provider($c);
                $verdict = 'Failed: the API key was rejected. Nothing was charged'.($provider === null ? '' : " by {$provider}").'.';
                if ($followedBy !== null) {
                    $tone = 'zinc';
                    $verdict .= " Calibration {$followedBy} ran after it with a working key. Nothing to do.";
                } else {
                    $tone = 'red';
                    $verdict .= $paid ? ' Needs a working key and your approval to retry.' : ' Needs a working key to retry.';
                    $needs = ['kind' => 'credentials', 'action' => "Fix the judges' API key, then approve a retry of calibration {$id}"];
                }
                break;

            case $state === 'stopped_at_cap':
                $ended = 'budget';
                $label = 'Budget reached';
                $verdict = 'Stopped: it reached its '.$money($c['cap_usd'] === null ? null : (float) $c['cap_usd']).' budget ('.$money((float) $c['spent_usd']).' spent).';
                if ($followedBy !== null) {
                    $tone = 'zinc';
                    $verdict .= " Calibration {$followedBy} carried on after it. Nothing to do.";
                } else {
                    $tone = 'amber';
                    $verdict .= ' Needs your approval of a new budget to finish.';
                    $needs = $paid ? ['kind' => 'paid', 'action' => "Approve a new budget to finish calibration {$id}"] : null;
                }
                break;

            default: // `stopped`: the agent stopped it, usually to fix a problem it found.
                if ($followedBy !== null) {
                    $ended = 'fixed';
                    $label = 'Stopped to fix a problem';
                    $tone = 'zinc';
                    $verdict = $resumed
                        ? "Stopped to fix a problem, then resumed as calibration {$followedBy} under the same approval. Nothing to do."
                        : "Stopped to fix a problem; calibration {$followedBy} replaced it with a fresh run. Nothing to do.";
                } else {
                    $ended = 'stopped';
                    $label = 'Stopped, not resumed';
                    $tone = 'amber';
                    $verdict = 'Stopped before it finished.'.$cost.($paid ? ' Needs your approval to run it again.' : ' It can be run again.');
                    $needs = $paid ? ['kind' => 'paid', 'action' => "Approve a re-run of calibration {$id}"] : null;
                }
        }

        return ['ended' => $ended, 'ended_label' => $label, 'tone' => $tone, 'followed_by' => $followedBy, 'resumed' => $resumed,
            'verdict' => $verdict, 'needs_owner' => $needs];
    }

    /**
     * @param  array<string,mixed>  $c
     * @param  list<array<string,mixed>>  $all
     * @return array{0: ?int, 1: bool} the calibration after it, and whether that one resumes it
     */
    private static function after(array $c, array $all): array
    {
        $id = (int) $c['id'];
        // A resume chain shares its original: 7 and 8 both resume 6, so 8 resumes 7's work too.
        $root = (int) ($c['resumes_id'] ?? $id);
        $resumes = array_filter($all, static fn ($o) => (int) $o['id'] > $id && (int) ($o['resumes_id'] ?? 0) === $root);
        if ($resumes !== []) {
            return [min(array_map(static fn ($o) => (int) $o['id'], $resumes)), true];
        }
        $criteria = $c['criteria'] ?? null;
        $key = $criteria === null ? null : implode(',', self::sorted($criteria));
        $later = array_filter($all, static function ($o) use ($id, $key): bool {
            $k = ($o['criteria'] ?? null) === null ? null : implode(',', self::sorted($o['criteria']));

            return (int) $o['id'] > $id && $k === $key;
        });

        return $later === [] ? [null, false] : [min(array_map(static fn ($o) => (int) $o['id'], $later)), false];
    }

    /** @param list<string> $list */
    private static function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    /** @param array<string,string> $labels */
    private static function result(array $c, array $labels): string
    {
        $parts = [];
        foreach ($c['selection'] ?? [] as $crit => $s) {
            $name = self::criterion((string) $crit, $labels);
            $parts[] = ($s['selected'] ?? null) !== null
                ? self::judgeName((string) $s['selected'])." is reliable enough for {$name} and takes over scoring it"
                : "no judge is reliable enough yet for {$name}, so the reference panel keeps scoring";
        }

        return $parts === [] ? 'no decision was recorded' : implode('; ', $parts);
    }

    /** The provider every judge belongs to, when they share one. */
    private static function provider(array $c): ?string
    {
        $models = array_values((array) ($c['judges'] ?? []));
        if ($models !== [] && array_filter($models, static fn ($m) => ! str_starts_with((string) $m, 'claude-')) === []) {
            return 'Anthropic';
        }

        return null;
    }
}
