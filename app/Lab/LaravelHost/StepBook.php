<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/**
 * The bookkeeping every `laravel-host` package's checks share: what each step
 * looked at, the problems it saw and what it could not judge, turned into the
 * steps and failures a lane report carries (the same shape LaravelJobsChecks
 * returns).
 *
 * A step is one of three things:
 *
 * - **pass**: everything it looked at met the expectation, and it looked at
 *   something;
 * - **fail**: a problem was observed (a scenario never observed is a problem);
 * - **unknown**: the step could not be judged and nothing it did judge failed.
 *   An unknown step never counts as a pass.
 *
 * Expectations live in each package's checks class, written by hand from what
 * the package promises; nothing is captured from a run and replayed.
 */
final class StepBook
{
    /** @var array<string, list<string>> */
    private array $problems;

    /** @var array<string, list<string>> */
    private array $unknown;

    /** @var array<string, int> */
    private array $looked;

    /**
     * @param  list<string>  $steps
     * @param  array<string, mixed>  $scenarios  the in-process driver's observations, by scenario id
     */
    public function __construct(private readonly array $steps, private readonly array $scenarios)
    {
        $this->problems = array_fill_keys($steps, []);
        $this->unknown = array_fill_keys($steps, []);
        $this->looked = array_fill_keys($steps, 0);
    }

    /**
     * One in-process observation: null (and a problem) when it never arrived or threw.
     *
     * @return array<string,mixed>|null
     */
    public function obs(string $step, string $id): ?array
    {
        $this->looked[$step]++;
        $o = $this->scenarios[$id] ?? null;
        if (! is_array($o)) {
            $this->problems[$step][] = "{$id}: never observed";

            return null;
        }
        if (isset($o['error'])) {
            $this->problems[$step][] = "{$id}: threw ".self::short((string) $o['error']);

            return null;
        }

        return $o;
    }

    /** One live observation (from the client leg): null (and a problem) when it never arrived. @return array<string,mixed>|null */
    public function live(string $step, string $id, mixed $value): ?array
    {
        $this->looked[$step]++;
        if (! is_array($value)) {
            $this->problems[$step][] = "live {$id}: never observed";

            return null;
        }
        if (isset($value['error'])) {
            $this->problems[$step][] = "live {$id}: failed ".self::short((string) $value['error']);

            return null;
        }

        return $value;
    }

    public function is(string $step, string $id, mixed $got, mixed $want, string $why): void
    {
        if ($got !== $want) {
            $this->problems[$step][] = "{$id}: {$why} (got ".self::short($got).')';
        }
    }

    public function problem(string $step, string $text): void
    {
        $this->problems[$step][] = $text;
    }

    public function unknown(string $step, string $text): void
    {
        $this->unknown[$step][] = $text;
    }

    public function look(string $step): void
    {
        $this->looked[$step]++;
    }

    /**
     * `host-boots`: `/up` answered 200 with the framework's own health answer.
     * PHP's server answers 200 with a fatal error's text when the application
     * never boots, so the status alone proves nothing.
     */
    public function hostBoots(array $run, string $step = 'host-boots'): void
    {
        $this->look($step);
        if (($run['host_boots']['status'] ?? null) !== 200) {
            $this->problem($step, '/up answered '.self::short($run['host_boots']['status'] ?? null).', not 200');
        } elseif (($run['host_boots']['health_page'] ?? null) !== true) {
            $this->problem($step, '/up answered 200 without the framework\'s health page: the application did not boot');
        }
    }

    /** `versions`: the in-process driver recorded which version of the package the host loaded, from its changelog. */
    public function versions(array $run, string $repo, string $step = 'versions'): void
    {
        $this->look($step);
        $v = (array) ($run['inproc']['versions'][$repo] ?? []);
        if (! is_string($v['changelog'] ?? null) || $v['changelog'] === '') {
            $this->problem($step, "the run did not record which {$repo} it loaded");
        }
        if (($v['installed'] ?? null) !== true) {
            $this->problem($step, "{$repo} was not installed in the host the run drove");
        }
    }

    /** Mark each of these steps unknown: the served host is not reading the run's database. @param list<string> $steps */
    public function unknownWhenInvisible(array $run, array $steps): bool
    {
        if (($run['fixture_visible'] ?? null) === true) {
            return true;
        }
        foreach ($steps as $step) {
            $this->unknown($step, 'the seeded fixture was not visible over HTTP, so the served host is not reading the run\'s database: nothing it answered measures the package');
        }

        return false;
    }

    /**
     * The steps and failures, in step order, with every capture error as a failure of its own.
     *
     * @param  list<mixed>  $errors
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string, unknown:bool}>}
     */
    public function result(array $errors): array
    {
        $steps = [];
        $failures = [];
        foreach ($this->steps as $i => $call) {
            $isUnknown = $this->problems[$call] === [] && $this->unknown[$call] !== [];
            if (! $isUnknown && $this->problems[$call] === [] && $this->looked[$call] === 0) {
                $this->problems[$call][] = 'nothing was observed to check';
            }
            $pass = $this->problems[$call] === [] && $this->unknown[$call] === [];
            $unknownText = array_map(static fn (string $u): string => 'unknown: '.$u, $this->unknown[$call]);
            $steps[] = ['index' => $i, 'call' => $call, 'by' => 'lab', 'pass' => $pass, 'unknown' => $isUnknown,
                'problems' => array_slice([...$this->problems[$call], ...$unknownText], 0, 40),
                'text' => $pass ? "{$this->looked[$call]} observation(s) checked" : ($isUnknown ? $unknownText[0] : count($this->problems[$call]).' problem(s)')];
            if (! $pass) {
                $failures[] = ['check' => $call, 'step' => $i, 'unknown' => $isUnknown,
                    'detail' => implode('; ', array_slice($isUnknown ? $unknownText : $this->problems[$call], 0, 8))];
            }
        }
        foreach ($errors as $error) {
            $failures[] = ['check' => 'capture', 'step' => null, 'unknown' => false, 'detail' => self::short($error)];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** The capture errors a run carries: the runner's, the in-process driver's and the client leg's. @return list<string> */
    public static function errors(array $run): array
    {
        return array_values(array_map('strval', [
            ...(array) ($run['errors'] ?? []),
            ...(array) ($run['inproc']['errors'] ?? []),
            ...array_map(static fn ($e): string => 'client leg: '.(is_string($e) ? $e : json_encode($e)), (array) ($run['live']['errors'] ?? [])),
        ]));
    }

    /** True when every failure is a step that could not be judged: the verdict is unknown, not fail. */
    public static function onlyUnknown(array $failures): bool
    {
        return $failures !== [] && array_filter($failures, static fn (array $f): bool => ($f['unknown'] ?? false) !== true) === [];
    }

    public static function short(mixed $value): string
    {
        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 199).'...' : $text;
    }
}
