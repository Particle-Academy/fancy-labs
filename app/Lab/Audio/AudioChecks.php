<?php

declare(strict_types=1);

namespace App\Lab\Audio;

use App\Lab\LaravelHost\StepBook;

final class AudioChecks
{
    public const STEPS = ['ssr', 'worklet', 'tracks', 'tempo', 'graphs', 'flash', 'bands', 'groups'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        $book->is('worklet', 'schema', $capture['schema'] ?? null, 'flabs.audio-consumer.v1', 'original browser observations are required');
        $book->is('worklet', 'driver exit', $exit, 0, 'a partial capture never passes');
        $book->is('ssr', 'globals', $capture['ssr']['browser_globals'] ?? null, [], 'imports run in Node without browser globals');
        $book->is('ssr', 'imports', $capture['ssr']['imports'] ?? null, ['core', 'analysis', 'modulate'], 'all documented browser-free entries import');
        $worklet = $capture['worklet'] ?? [];
        $book->is('worklet', 'mode', $worklet['mode'] ?? null, 'worklet', 'main-thread fallback is not an AudioWorklet pass');
        $book->is('worklet', 'module', $worklet['module'] ?? null, '/dist/worklet.js', 'load the installed candidate worklet');
        $book->is('worklet', 'frames', ($worklet['frames'] ?? 0) >= 10, true, 'the real worklet produces multiple frames');
        $book->is('worklet', 'centroid', abs((float) ($worklet['centroid'] ?? 0) - 1000) < 50, true, 'measure the generated 1 kHz tone');
        $book->is('worklet', 'level', ($worklet['rms'] ?? 0) > 0.1 && ($worklet['rms'] ?? 2) < 0.8, true, 'actual tone samples reach analysis');
        $liveBands = $worklet['frequencies'] ?? [];
        $levels = $worklet['levels'] ?? [];
        $book->is('bands', 'live readout', count($liveBands) === 8 && count($levels) === 8, true, 'the live getter describes its actual eight measured bands');
        if (count($levels) === 8) {
            $index = array_search(max($levels), $levels, true);
            $band = $liveBands[$index] ?? [];
            $book->is('bands', 'live strongest tone', ($band['lower'] ?? INF) <= 1000 && ($band['upper'] ?? 0) > 1000, true, 'the actual worklet maximum agrees with the live frequency readout');
        }
        foreach (['bands_before', 'bands_after'] as $key) {
            $book->is('bands', $key, array_key_exists($key, $worklet) && $worklet[$key] === null, true, 'no frequency readout without an open audio context');
        }
        $book->is('tracks', 'cases', array_column($capture['tracks'] ?? [], 'case'), ['active', 'late'], 'active and late-arriving synthetic streams both stop');
        foreach ($capture['tracks'] ?? [] as $case) {
            $before = $case['before'] ?? [];
            $after = $case['after'] ?? [];
            $book->is('tracks', ($case['case'] ?? '').' original tracks', array_column($before, 'kind'), ['audio', 'video'], 'real browser audio and video tracks are owned by this consumer');
            $book->is('tracks', ($case['case'] ?? '').' initially live', array_column($before, 'state'), ['live', 'live'], 'tracks exist before the package releases them');
            $book->is('tracks', ($case['case'] ?? '').' same tracks', array_column($after, 'id'), array_column($before, 'id'), 'inspect the original track objects');
            $book->is('tracks', ($case['case'] ?? '').' stopped', array_column($after, 'state'), ['ended', 'ended'], 'the package, before host cleanup, releases every track');
            $book->is('tracks', ($case['case'] ?? '').' capture off', $case['capturing_after'] ?? null, false, 'stop ends capture');
        }
        $book->is('tempo', 'corpus', array_column($capture['tempo'] ?? [], 'truth'), [60, 90, 120, 128, 140, 174], 'use the full documented click corpus');
        foreach ($capture['tempo'] ?? [] as $row) {
            $truth = (float) ($row['truth'] ?? 0);
            $book->is('tempo', $truth.' accuracy', $truth > 0 && abs((float) ($row['measured'] ?? 0) / max(1, $truth) - 1) <= 0.005, true, 'measured tempo is within 0.5 percent of the generated clock');
            $book->is('tempo', $truth.' options', $row['options'] ?? null, [], 'default options, with no per-answer preferred range');
            $book->is('tempo', $truth.' confidence', ($row['confidence'] ?? 0) > 0.9, true, 'the clean click track is confidently measured');
            $book->is('tempo', $truth.' frames', ($row['frames'] ?? 0) >= 1800, true, 'analyse the full twenty seconds at 48 kHz');
        }
        $book->is('graphs', 'controls', array_column($capture['graphs'] ?? [], 'case'), ['cycle', 'nodes', 'outputs', 'inputs', 'lfo', 'unknown'], 'exercise cycles, configured limits and unknown fields');
        foreach ($capture['graphs'] ?? [] as $row) {
            $book->is('graphs', ($row['case'] ?? '').' constructor', $row['constructor_threw'] ?? null, true, 'invalid graphs cannot start');
            $book->is('graphs', ($row['case'] ?? '').' replacement', $row['replacement']['ok'] ?? null, false, 'invalid replacement refuses');
            $book->is('graphs', ($row['case'] ?? '').' error', ! empty($row['replacement']['errors']), true, 'refusal explains the graph error');
            $book->is('graphs', ($row['case'] ?? '').' unchanged', $row['after'] ?? null, $row['before'] ?? [], 'the running graph survives a refused replacement');
        }
        $flash = $capture['flash'] ?? [];
        $book->is('flash', 'forced output', $flash['forced'] ?? null, ['brightness'], 'the host enforces brightness regardless of the graph author');
        $book->is('flash', 'untrusted flag', $flash['graph_flashing'] ?? null, false, 'the control attempts to evade the flag');
        $turns = [];
        $direction = 0;
        $previous = null;
        foreach ($flash['series'] ?? [] as $point) {
            if (! is_array($point) || count($point) !== 2 || ! is_numeric($point[0]) || ! is_numeric($point[1]) || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1])) {
                $book->is('flash', 'finite samples', false, true, 'retain actual finite output samples');

                continue;
            }
            if ($previous !== null) {
                $book->is('flash', 'clock', $point[0] > $previous[0], true, 'sample times increase');
                $delta = $point[1] - $previous[1];
                if (abs($delta) > 1e-7) {
                    $next = $delta > 0 ? 1 : -1;
                    if ($direction !== 0 && $next !== $direction) {
                        $turns[] = (float) $point[0];
                    }
                    $direction = $next;
                }
            }
            $previous = $point;
        }
        $book->is('flash', 'real variation', count($turns) >= 4, true, 'a frozen or unmeasured output cannot pass');
        foreach ($turns as $time) {
            $count = count(array_filter($turns, static fn ($turn) => $turn > $time - 1 + 1e-7 && $turn <= $time));
            $book->is('flash', 'rolling second', $count <= 3, true, 'the default permits at most three direction changes per rolling second');
        }
        $book->is('bands', 'corpus', array_map(static fn ($row) => [$row['count'] ?? null, $row['sample_rate'] ?? null], $capture['bands'] ?? []), [[3, 16000], [3, 48000], [8, 16000], [8, 48000], [16, 16000], [16, 48000], [32, 16000], [32, 48000]], 'include every band count and a Nyquist-clamped sample rate');
        foreach ($capture['bands'] ?? [] as $row) {
            $count = (int) ($row['count'] ?? 0);
            $top = min(16000, (float) ($row['sample_rate'] ?? 0) / 2);
            $frequencies = $row['frequencies'] ?? [];
            $book->is('bands', 'readout count', count($frequencies), $count, 'one readout per measured band');
            if ($count < 1 || $top <= 40) {
                continue;
            }
            $edges = $count === 3 ? [40, 250, 4000, $top] : array_map(static fn ($i) => 40 * ($top / 40) ** ($i / $count), range(0, $count));
            foreach ($frequencies as $i => $band) {
                foreach (['lower' => $edges[$i] ?? 0, 'upper' => $edges[$i + 1] ?? 0, 'centre' => sqrt(($edges[$i] ?? 0) * ($edges[$i + 1] ?? 0))] as $key => $expected) {
                    $book->is('bands', $key.' '.$i, abs((float) ($band[$key] ?? -1) - $expected) < 1e-6, true, 'the readout describes the documented analyser edges');
                }
            }
            $active = $frequencies[$row['dominant'] ?? -1] ?? [];
            $tone = (float) ($row['tone'] ?? 0);
            $book->is('bands', 'actual measured band', $tone >= ($active['lower'] ?? INF) && $tone < ($active['upper'] ?? 0), true, 'the reported strongest band contains the independently generated tone');
            $centroid = (float) ($row['centroid'] ?? 0);
            $expected = $centroid <= 20 ? 0 : min(1, log($centroid / 20) / log(1000));
            $book->is('bands', 'brightness', abs((float) ($row['brightness'] ?? -1) - $expected) < 0.002, true, 'brightness is the measured centroid in pitch');
        }
        $book->is('groups', 'corpus', array_column($capture['groups'] ?? [], 'kind'), ['kick', 'hat'], 'include clean low and high attacks');
        foreach ($capture['groups'] ?? [] as $row) {
            $wanted = ($row['kind'] ?? '') === 'kick' ? 'low' : 'high';
            $unwanted = $wanted === 'low' ? 'high' : 'low';
            $truth = $row['truth'] ?? [];
            $hits = $row[$wanted] ?? [];
            $book->is('groups', $wanted.' real attacks', count($truth) === 8 && count($hits) === count($truth), true, 'every clean generated attack is counted once');
            foreach ($truth as $i => $time) {
                $book->is('groups', $wanted.' timing '.$i, isset($hits[$i]) && abs($hits[$i] - $time) < 0.05, true, 'group attacks align with the generated clock');
            }
            $book->is('groups', $unwanted.' crosstalk', count($row[$unwanted] ?? []) <= ($wanted === 'high' ? 1 : 0), true, 'a clean attack does not become noise in the opposite group');
        }
        foreach (['browser_closed', 'server_closed'] as $key) {
            $book->is('worklet', $key, $capture['cleanup'][$key] ?? null, true, 'the finite consumer closes its owned resources');
        }

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
