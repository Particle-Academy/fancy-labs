<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use RuntimeException;

/**
 * One family's committed fixture (lanes/language-twins/<family>): `input.json`,
 * which the drivers read, and `expected.json`, which ONLY the judge reads.
 *
 * Expected values are worked out by hand from the packages' documentation and
 * the formats' own specifications, never captured from a package. Each case
 * says where its value comes from (`source`).
 *
 * A case expects one answer from every runtime (`expect`), or, where the
 * packages document a difference, one answer per runtime (`each`) with the
 * documented reason (`why`). A case some runtimes do not have names the ones
 * that do (`runtimes`), with a `why` too.
 *
 * `agree` is for the rare value the documents promise is IDENTICAL everywhere
 * without giving it (a fingerprint): every runtime must answer text matching
 * the pattern, and all of them the same text.
 *
 * Anything looser is refused here, so a weak definition cannot quietly pass a run.
 */
final class TwinCases
{
    public const RUNTIMES = ['php', 'node', 'python'];

    /** @var list<string> */
    public readonly array $runtimes;

    /** @var array<string, array{what:string, why:?string, runtimes:list<string>, agree:?string, each:array<string,\stdClass>}> */
    public readonly array $cases;

    /** @var list<mixed> */
    private readonly array $input;

    public function __construct(public readonly string $family, \stdClass $input, \stdClass $expected)
    {
        $runtimes = (array) ($expected->runtimes ?? []);
        if (($input->family ?? null) !== $family || ($expected->family ?? null) !== $family) {
            throw new RuntimeException("The {$family} fixture names another family.");
        }
        if (count($runtimes) < 2 || array_diff($runtimes, self::RUNTIMES) !== [] || array_unique($runtimes) !== $runtimes) {
            throw new RuntimeException("The {$family} fixture needs at least two known runtimes.");
        }
        $this->runtimes = array_values($runtimes);

        $this->input = array_values((array) ($input->cases ?? []));
        $asked = [];
        foreach ((array) ($input->cases ?? []) as $case) {
            if (! $case instanceof \stdClass || array_diff(array_keys((array) $case), ['id', 'op', 'args']) !== []) {
                throw new RuntimeException("A {$family} input case holds only id, op and args: the drivers never see an expected value.");
            }
            $asked[] = (string) ($case->id ?? '');
        }
        $cases = [];
        foreach ((array) ($expected->cases ?? []) as $case) {
            $id = (string) ($case->id ?? '');
            $cases[$id] = $this->case($id, $case);
        }
        if ($asked === [] || in_array('', $asked, true) || array_unique($asked) !== $asked
            || $asked !== array_map('strval', array_keys($cases)) || count((array) $expected->cases) !== count($cases)) {
            throw new RuntimeException("The {$family} input and expected cases must be the same unique ids in the same order.");
        }
        $this->cases = $cases;
    }

    /** @return list<\stdClass> the cases this runtime answers: id, op and args only */
    public function asked(string $runtime): array
    {
        return array_values(array_filter($this->input, fn (\stdClass $case): bool => in_array($runtime, $this->cases[$case->id]['runtimes'], true)));
    }

    public static function dir(string $family): string
    {
        return base_path('lanes/language-twins/'.TwinPackages::assertFamily($family));
    }

    public static function load(string $family): self
    {
        $read = static fn (string $file): \stdClass => json_decode((string) file_get_contents(self::dir($family).'/'.$file), false, 512, JSON_THROW_ON_ERROR);

        return new self($family, $read('input.json'), $read('expected.json'));
    }

    /** @return array{what:string, why:?string, runtimes:list<string>, agree:?string, each:array<string,\stdClass>} */
    private function case(string $id, \stdClass $case): array
    {
        $fail = fn (string $problem): RuntimeException => new RuntimeException("{$this->family} case {$id}: {$problem}.");
        foreach (['what', 'source'] as $key) {
            if (! is_string($case->{$key} ?? null) || trim($case->{$key}) === '') {
                throw $fail("needs `{$key}`");
            }
        }
        $why = is_string($case->why ?? null) && trim($case->why) !== '' ? $case->why : null;
        $runtimes = isset($case->runtimes) ? array_values((array) $case->runtimes) : $this->runtimes;
        if ($runtimes === [] || array_diff($runtimes, $this->runtimes) !== []) {
            throw $fail('names a runtime this family does not have');
        }
        if (count($runtimes) < count($this->runtimes) && $why === null) {
            throw $fail('leaves a runtime out without saying why');
        }

        if (count(array_filter([isset($case->expect), isset($case->each), isset($case->agree)])) !== 1) {
            throw $fail('needs exactly one of `expect`, `each` and `agree`');
        }
        if (isset($case->agree)) {
            if (! is_string($case->agree) || @preg_match('/'.$case->agree.'/', '') !== 0 || count($runtimes) < 2) {
                throw $fail('`agree` needs a pattern that empty text does not match, and two runtimes');
            }

            return ['what' => $case->what, 'why' => $why, 'runtimes' => $runtimes, 'agree' => $case->agree, 'each' => []];
        }
        $differs = isset($case->each);
        $each = $differs ? (array) $case->each : array_fill_keys($runtimes, $case->expect);
        if (array_diff($runtimes, array_keys($each)) !== [] || count($each) !== count($runtimes)) {
            throw $fail('`each` must answer for exactly its runtimes');
        }
        foreach ($each as $answer) {
            $keys = $answer instanceof \stdClass ? array_keys((array) $answer) : [];
            if ($keys !== ['ok'] && ($keys !== ['error'] || ! is_string($answer->error) || $answer->error === '')) {
                throw $fail('an expectation is one `ok` value or one `error` name');
            }
        }
        if ($differs) {
            $first = reset($each);
            if ($why === null || array_filter($each, static fn (\stdClass $a): bool => ! TwinChecks::same($first, $a)) === []) {
                throw $fail('a per-runtime expectation needs a real difference and its documented `why`');
            }
        }

        return ['what' => $case->what, 'why' => $why, 'runtimes' => $runtimes, 'agree' => null, 'each' => $each];
    }
}
