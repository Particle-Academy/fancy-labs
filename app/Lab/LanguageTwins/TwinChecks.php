<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

/**
 * Judges what each runtime's driver answered against the family's committed
 * expectations (TwinCases). Every runtime is held to the expected value, so
 * twins that agree on a wrong answer all fail.
 *
 * It fails closed: a runtime that is missing or exited non-zero, a case never
 * answered, and an answer nobody asked for are failures, not gaps.
 *
 * Values are compared as JSON: an object is not a list, key order does not
 * matter, a number is not its text, and 150 is 150.0. Nothing is rounded.
 */
final class TwinChecks
{
    /**
     * @param  array{errors: list<string>, runtimes: array<string, array{exit:?int, answers:list<mixed>}>}  $capture
     * @return array{steps: list<array{index:int, call:string, by:string, pass:bool, problems:list<string>, text:string}>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(TwinCases $cases, array $capture): array
    {
        $failures = [];
        foreach ($capture['errors'] as $error) {
            $failures[] = ['check' => 'capture', 'step' => null, 'detail' => $error];
        }
        $runtimeFailed = static function (string $detail) use (&$failures): void {
            $failures[] = ['check' => 'runtime', 'step' => null, 'detail' => $detail];
        };
        foreach (array_diff(array_keys($capture['runtimes']), $cases->runtimes) as $extra) {
            $runtimeFailed("{$extra} answered, but the {$cases->family} family has no {$extra} package");
        }

        $answers = [];
        foreach ($cases->runtimes as $runtime) {
            $answers[$runtime] = [];
            $ran = $capture['runtimes'][$runtime] ?? null;
            if ($ran === null) {
                $runtimeFailed("{$runtime} never answered");

                continue;
            }
            if ($ran['exit'] !== 0) {
                $runtimeFailed("the {$runtime} driver exited ".var_export($ran['exit'], true));
            }
            foreach ($ran['answers'] as $answer) {
                $id = $answer instanceof \stdClass && is_string($answer->id ?? null) ? $answer->id : null;
                if ($id === null || ! in_array($runtime, $cases->cases[$id]['runtimes'] ?? [], true) || isset($answers[$runtime][$id])) {
                    $failures[] = ['check' => 'unexpected', 'step' => null, 'detail' => "{$runtime} gave an answer nobody asked for: ".self::show($id ?? $answer)];

                    continue;
                }
                unset($answer->id);
                $answers[$runtime][$id] = $answer;
            }
        }

        $steps = [];
        foreach ($cases->cases as $id => $case) {
            $index = count($steps) + 1;
            $problems = [];
            $agreed = null;
            foreach ($case['runtimes'] as $runtime) {
                $got = $answers[$runtime][$id] ?? null;
                if ($case['agree'] !== null) {
                    $text = is_string($got?->ok ?? null) && preg_match('/'.$case['agree'].'/', $got->ok) === 1 ? $got->ok : null;
                    $agreed ??= $text;
                    if ($text !== null && $text === $agreed) {
                        continue;
                    }
                    $problem = "{$runtime}: expected ".($agreed === null ? "text matching {$case['agree']}" : "the same as the others, {$agreed}").', got '.self::show($got);
                } else {
                    $want = $case['each'][$runtime];
                    if ($got !== null && self::same($want, $got)) {
                        continue;
                    }
                    $problem = "{$runtime}: ".self::difference($want, $got);
                }
                $problem = $got === null ? "{$runtime} never answered" : $problem;
                $problems[] = $problem;
                $failures[] = ['check' => $got === null ? 'unanswered' : 'answer', 'step' => $index, 'detail' => "{$id}: {$problem}"];
            }
            $steps[] = ['index' => $index, 'call' => (string) $id, 'by' => implode(', ', $case['runtimes']), 'pass' => $problems === [],
                'problems' => $problems, 'text' => $case['what'].($case['why'] === null ? '' : ' ('.$case['why'].')')];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    public static function same(mixed $want, mixed $got): bool
    {
        if ((is_int($want) || is_float($want)) && (is_int($got) || is_float($got))) {
            if (is_int($want) && is_int($got)) {
                return $want === $got;
            }
            // Through a double only where the integer survives the trip.
            $exact = static fn (int|float $n): bool => is_float($n) || (int) (float) $n === $n;

            return (float) $want === (float) $got && $exact($want) && $exact($got);
        }
        if ($want instanceof \stdClass || $got instanceof \stdClass) {
            if (! $want instanceof \stdClass || ! $got instanceof \stdClass) {
                return false;
            }
            [$want, $got] = [(array) $want, (array) $got];
            if (array_diff_key($want, $got) !== [] || array_diff_key($got, $want) !== []) {
                return false;
            }
        } elseif (! is_array($want) || ! is_array($got)) {
            return $want === $got;
        } elseif (count($want) !== count($got)) {
            return false;
        }
        foreach ($want as $key => $value) {
            if (! self::same($value, $got[$key])) {
                return false;
            }
        }

        return true;
    }

    /** The first place two answers differ, so a long document names its own defect. */
    private static function difference(mixed $want, mixed $got, string $path = ''): string
    {
        $both = [is_object($want) ? (array) $want : $want, is_object($got) ? (array) $got : $got];
        if (is_object($want) === is_object($got) && is_array($both[0]) && is_array($both[1])) {
            foreach (array_unique([...array_keys($both[0]), ...array_keys($both[1])]) as $key) {
                $at = $path === '' ? (string) $key : "{$path}.{$key}";
                if (! array_key_exists($key, $both[1])) {
                    return "{$at} is missing, expected ".self::show($both[0][$key]).(isset($both[1]['error']) ? ' (it refused: '.self::show($both[1]['error']).')' : '');
                }
                if (! array_key_exists($key, $both[0])) {
                    return "{$at} was not expected: ".self::show($both[1][$key]);
                }
                if (! self::same($both[0][$key], $both[1][$key])) {
                    return self::difference($both[0][$key], $both[1][$key], $at);
                }
            }
        }

        return ($path === '' ? '' : "{$path}: ").'expected '.self::show($want).', got '.self::show($got);
    }

    private static function show(mixed $value): string
    {
        $text = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return strlen($text) > 1500 ? mb_strcut($text, 0, 1500).'...' : $text;
    }
}
