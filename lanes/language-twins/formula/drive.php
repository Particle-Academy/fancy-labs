<?php

declare(strict_types=1);

use FancyFormula\Engine;
use FancyFormula\ExternalProvider;
use FancyFormula\FixedClock;
use FancyFormula\Formula;
use FancyFormula\FormulaError;
use FancyFormula\FunctionPolicy;
use FancyFormula\Limits;
use FancyFormula\Options;
use FancyFormula\ProviderContext;
use FancyFormula\Seed;

/** The formula family through particle-academy/fancy-formula. Twin of drive.mjs. */
$array = static fn (mixed $value): array => json_decode(json_encode($value, JSON_PRESERVE_ZERO_FRACTION), true);

$engine = static function (?stdClass $host): Engine {
    $provider = $host->provider ?? null;

    return new Engine(new Options(
        limits: isset($host->limits) ? Limits::defaults()->with(...(array) $host->limits) : null,
        clock: isset($host->clock) ? new FixedClock(...$host->clock) : null,
        random: isset($host->seed) ? Seed::fromString($host->seed) : null,
        providers: $provider === null ? [] : [new class($provider) implements ExternalProvider
        {
            public function __construct(private readonly stdClass $provider) {}

            public function name(): string
            {
                return $this->provider->name;
            }

            public function call(array $args, ProviderContext $context): array
            {
                return (array) ($this->provider->answers->{$args[0]['v']} ?? ['t' => 'error', 'v' => '#N/A']);
            }
        }],
        functions: isset($host->deny) ? FunctionPolicy::all()->deny($host->deny) : null,
    ));
};

$value = static fn (array $cell): mixed => match ($cell['t']) {
    'number', 'bool' => $cell['v'],
    'string' => ['text' => $cell['v']],
    'error' => ['error' => $cell['v']],
    'empty' => null,
};
$sorted = static function (array $items): array {
    $items = array_values(array_unique($items));
    sort($items, SORT_STRING);

    return $items;
};
$source = static fn (stdClass $args): string => $args->source.str_repeat($args->repeat ?? '', $args->times ?? 0);

return [
    'ops' => [
        'evaluate' => static function (stdClass $args) use ($engine, $array, $value, $sorted): array {
            $r = $engine($args->host ?? null)->evaluate($array($args->request))->toArray();
            if ($r['ok']) {
                return ['results' => (object) array_map(static fn (array $one): mixed => $value($one['value']), $r['results'])];
            }

            return ['refused' => $r['code']]
                + (isset($r['diagnostics']) ? ['codes' => $sorted(array_column($r['diagnostics'], 'code'))] : [])
                + (isset($r['violations']) ? ['violations' => $sorted(array_map(static fn (array $v): string => $v['input'].' '.$v['rule'], $r['violations']))] : [])
                + (isset($r['limit']) ? ['limit' => $r['limit']] : [])
                + (isset($r['results']) ? ['partial results' => true] : []);
        },
        'trace' => static function (stdClass $args) use ($engine, $array): array {
            $r = $engine(null)->evaluate($array($args->request))->toArray();
            $trace = $r['traces'][$args->output];
            $step = $trace['steps'][0];

            return ['formula' => $trace['formula'], 'display' => $r['results'][$args->output]['display'], 'fn' => $step['fn'], 'mode' => $step['mode'],
                'sorted' => $step['lookup']['sorted'], 'bracket' => $step['lookup']['bracket'], 'returned' => $step['lookup']['returned']];
        },
        'check' => static function (stdClass $args) use ($engine, $array, $sorted): array {
            $report = $engine($args->host ?? null)->check($array($args->request));

            return ['ok' => $report->ok(), 'errors' => $sorted(array_map(static fn (array $d): string => $d['target'].' '.$d['code'],
                array_filter($report->toArray()['diagnostics'], static fn (array $d): bool => $d['severity'] === 'error')))];
        },
        'parse' => static function (stdClass $args) use ($source): array {
            $formula = Formula::parse($source($args));
            $references = $formula->references()->toArray();

            return ['normalized' => $formula->normalized(), 'names' => $references['names'], 'functions' => $references['functions']];
        },
        'parse-code' => static function (stdClass $args) use ($source): string {
            try {
                Formula::parse($source($args));
            } catch (FormulaError $e) {
                throw new DomainException($e->errorCode);
            }

            return 'parsed';
        },
        'fingerprint' => static fn (stdClass $args): string => $engine($args->host ?? null)->evaluate($array($args->request))->toArray()['fingerprint'],
        'fingerprint-moves' => static function (stdClass $args) use ($engine, $array): array {
            $of = static fn (Engine $e, array $request): string => $e->evaluate($request)->toArray()['fingerprint'];
            $request = $array($args->request);
            $first = $of($engine(null), $request);

            return ['repeated' => $of($engine(null), $request) === $first,
                'input_changed' => $of($engine(null), ['inputs' => $array($args->changed)] + $request) === $first,
                'clock_added' => $of($engine((object) ['clock' => ['2026-10-27T09:00:00', 'Europe/London']]), $request) === $first];
        },
    ],
    'error' => static fn (Throwable $e): ?string => match (true) {
        $e instanceof FormulaError => $e->errorCode.'@'.$e->at,
        $e instanceof DomainException => $e->getMessage(),
        default => null,
    },
];
