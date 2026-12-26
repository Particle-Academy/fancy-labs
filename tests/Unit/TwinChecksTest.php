<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\LanguageTwins\TwinCases;
use App\Lab\LanguageTwins\TwinChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The language-twins judge, over a small hand-written family. Every way a run
 * can be wrong must fail, and a correct run must pass.
 */
final class TwinChecksTest extends TestCase
{
    private const RUNTIMES = ['php', 'node', 'python'];

    private static function cases(?callable $change = null): TwinCases
    {
        $input = json_decode('{"family":"demo","cases":[
            {"id":"money","op":"pay","args":{"n":1}},
            {"id":"refused","op":"pay","args":{"n":-1}},
            {"id":"zone","op":"zone","args":{}},
            {"id":"empty","op":"empty","args":{}},
            {"id":"print","op":"print","args":{}}]}');
        $expected = json_decode('{"family":"demo","runtimes":["php","node","python"],"cases":[
            {"id":"money","what":"the amount","source":"the documented formula","expect":{"ok":{"amount":150,"exact":"12.30"}}},
            {"id":"refused","what":"a negative is refused","source":"README","expect":{"error":"InvalidInput:amount"}},
            {"id":"zone","what":"the zone","source":"README","why":"documented: Node prints UTC","each":{"php":{"ok":"+02:00"},"node":{"ok":"+00:00"},"python":{"ok":"+02:00"}}},
            {"id":"empty","what":"an empty map","source":"README","runtimes":["php","python"],"why":"Node has no such call","expect":{"ok":{}}},
            {"id":"print","what":"one fingerprint everywhere","source":"README","agree":"^sha256:[0-9a-f]{4}$"}]}');
        if ($change !== null) {
            $change($input, $expected);
        }

        return new TwinCases('demo', $input, $expected);
    }

    /** @return array<string,mixed> what three correct drivers write */
    private static function good(): array
    {
        $run = static fn (string $zone, bool $empty): array => ['exit' => 0, 'answers' => [
            (object) ['id' => 'money', 'ok' => (object) ['exact' => '12.30', 'amount' => 150.0]],
            (object) ['id' => 'refused', 'error' => 'InvalidInput:amount'],
            (object) ['id' => 'zone', 'ok' => $zone],
            ...($empty ? [(object) ['id' => 'empty', 'ok' => new \stdClass]] : []),
            (object) ['id' => 'print', 'ok' => 'sha256:00ff'],
        ]];

        return ['errors' => [], 'runtimes' => ['php' => $run('+02:00', true), 'node' => $run('+00:00', false), 'python' => $run('+02:00', true)]];
    }

    public function test_a_correct_run_passes_every_case(): void
    {
        $judged = TwinChecks::evaluate(self::cases(), self::good());

        self::assertSame([], $judged['failures']);
        self::assertCount(5, $judged['steps']);
        self::assertSame([true, true, true, true, true], array_column($judged['steps'], 'pass'));
    }

    /** @return array<string, array{0: callable(array<string,mixed>&): void, 1: string, 2: string}> */
    public static function broken(): array
    {
        return [
            'one runtime gives a wrong amount' => [static function (array &$r): void {
                $r['runtimes']['node']['answers'][0]->ok->amount = 150.01;
            }, 'answer', 'node'],
            'every runtime gives the SAME wrong amount' => [static function (array &$r): void {
                foreach (self::RUNTIMES as $t) {
                    $r['runtimes'][$t]['answers'][0]->ok->amount = 149;
                }
            }, 'answer', 'python'],
            'a number where text was expected' => [static function (array &$r): void {
                $r['runtimes']['php']['answers'][0]->ok->exact = 12.3;
            }, 'answer', 'php'],
            'a value where a refusal was expected' => [static function (array &$r): void {
                $r['runtimes']['python']['answers'][1] = (object) ['id' => 'refused', 'ok' => 0];
            }, 'answer', 'python'],
            'the wrong refusal' => [static function (array &$r): void {
                $r['runtimes']['python']['answers'][1]->error = 'TypeError';
            }, 'answer', 'python'],
            'a list where an object was expected' => [static function (array &$r): void {
                $r['runtimes']['php']['answers'][3]->ok = [];
            }, 'answer', 'php'],
            'a documented difference that is gone' => [static function (array &$r): void {
                $r['runtimes']['node']['answers'][2]->ok = '+02:00';
            }, 'answer', 'node'],
            'an extra key' => [static function (array &$r): void {
                $r['runtimes']['php']['answers'][0]->ok->bonus = null;
            }, 'answer', 'php'],
            'a case never answered' => [static function (array &$r): void {
                array_pop($r['runtimes']['python']['answers']);
            }, 'unanswered', 'python'],
            'a case answered twice' => [static function (array &$r): void {
                $r['runtimes']['python']['answers'][] = $r['runtimes']['python']['answers'][0];
            }, 'unexpected', 'python'],
            'a case nobody asked for' => [static function (array &$r): void {
                $r['runtimes']['node']['answers'][] = (object) ['id' => 'invented', 'ok' => 1];
            }, 'unexpected', 'node'],
            'an answer with neither a value nor a refusal' => [static function (array &$r): void {
                $r['runtimes']['node']['answers'][0] = (object) ['id' => 'money'];
            }, 'answer', 'node'],
            'a fingerprint that differs in one runtime' => [static function (array &$r): void {
                $r['runtimes']['python']['answers'][4]->ok = 'sha256:00fe';
            }, 'answer', 'python'],
            'the same nonsense where a fingerprint was expected' => [static function (array &$r): void {
                foreach (['php' => 4, 'node' => 3, 'python' => 4] as $t => $i) {
                    $r['runtimes'][$t]['answers'][$i]->ok = '';
                }
            }, 'answer', 'php'],
            'a runtime that is missing' => [static function (array &$r): void {
                unset($r['runtimes']['python']);
            }, 'runtime', 'python'],
            'a driver that crashed after writing its answers' => [static function (array &$r): void {
                $r['runtimes']['php']['exit'] = 255;
            }, 'runtime', 'php'],
            'a runtime this family does not have' => [static function (array &$r): void {
                $r['runtimes']['ruby'] = $r['runtimes']['php'];
            }, 'runtime', 'ruby'],
            'a capture error' => [static function (array &$r): void {
                $r['errors'][] = 'the disk is full';
            }, 'capture', 'disk'],
        ];
    }

    #[DataProvider('broken')]
    public function test_a_broken_run_fails_and_names_the_runtime(callable $break, string $check, string $names): void
    {
        $run = self::good();
        $break($run);
        $failures = TwinChecks::evaluate(self::cases(), $run)['failures'];

        self::assertNotSame([], $failures);
        self::assertContains($check, array_column($failures, 'check'));
        self::assertStringContainsString($names, implode("\n", array_column($failures, 'detail')));
    }

    public function test_an_empty_capture_fails_every_case(): void
    {
        $judged = TwinChecks::evaluate(self::cases(), ['errors' => [], 'runtimes' => []]);

        self::assertSame([false, false, false, false, false], array_column($judged['steps'], 'pass'));
        self::assertCount(3, array_filter($judged['failures'], static fn (array $f): bool => $f['check'] === 'runtime'));
    }

    /** @return array<string, array{0: callable(\stdClass, \stdClass): void}> */
    public static function weakDefinitions(): array
    {
        return [
            'an expectation without its case' => [static function ($i, $e): void {
                array_pop($i->cases);
            }],
            'a case without its expectation' => [static function ($i, $e): void {
                array_pop($e->cases);
            }],
            'a duplicate id' => [static function ($i, $e): void {
                $i->cases[1]->id = 'money';
                $e->cases[1]->id = 'money';
            }],
            'a difference with no reason' => [static function ($i, $e): void {
                unset($e->cases[2]->why);
            }],
            'a difference that is not one' => [static function ($i, $e): void {
                $e->cases[2]->each->node->ok = '+02:00';
            }],
            'a difference that skips a runtime' => [static function ($i, $e): void {
                unset($e->cases[2]->each->python);
            }],
            'a left-out runtime with no reason' => [static function ($i, $e): void {
                unset($e->cases[3]->why);
            }],
            'an unknown runtime' => [static function ($i, $e): void {
                $e->cases[3]->runtimes = ['php', 'perl'];
            }],
            'no source for the expected value' => [static function ($i, $e): void {
                unset($e->cases[0]->source);
            }],
            'both a value and a refusal' => [static function ($i, $e): void {
                $e->cases[0]->expect->error = 'x';
            }],
            'no expectation' => [static function ($i, $e): void {
                unset($e->cases[0]->expect);
            }],
            'an agreement anything satisfies' => [static function ($i, $e): void {
                $e->cases[4]->agree = '.*';
            }],
            'an agreement of one' => [static function ($i, $e): void {
                $e->cases[4]->runtimes = ['php'];
                $e->cases[4]->why = 'x';
            }],
            'no cases' => [static function ($i, $e): void {
                $i->cases = [];
                $e->cases = [];
            }],
            'an expected value given to the drivers' => [static function ($i, $e): void {
                $i->cases[0]->expect = 150;
            }],
        ];
    }

    #[DataProvider('weakDefinitions')]
    public function test_a_weak_definition_is_refused(callable $change): void
    {
        $this->expectException(RuntimeException::class);
        self::cases($change);
    }

    public function test_numbers_are_compared_exactly_and_big_integers_without_rounding(): void
    {
        self::assertTrue(TwinChecks::same(150, 150.0));
        self::assertFalse(TwinChecks::same(0.3, 0.1 + 0.2));
        self::assertFalse(TwinChecks::same(9007199254740993, 9007199254740992));
        self::assertFalse(TwinChecks::same(9007199254740993, 9007199254740992.0));
        self::assertFalse(TwinChecks::same(0, false));
        self::assertFalse(TwinChecks::same(null, ''));
        self::assertFalse(TwinChecks::same([1, 2], [2, 1]));
        self::assertTrue(TwinChecks::same((object) ['a' => 1, 'b' => 2], (object) ['b' => 2, 'a' => 1]));
    }
}
