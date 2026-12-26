<?php

declare(strict_types=1);

/*
 * Runs one family's job through its PHP package, as a consumer would:
 *
 *   php harness.php <job.json>
 *
 * The family's drive.php returns ['ops' => [name => callable(stdClass $args)],
 * 'error' => callable(Throwable): ?string]. Each case answers with the op's
 * value (`ok`) or the documented name of its refusal (`error`). A throw the
 * driver does not recognise is answered as `unexpected: ...`, which no
 * expectation matches.
 */

$job = json_decode((string) file_get_contents($argv[1]), false, 512, JSON_THROW_ON_ERROR);
require $job->project.'/vendor/autoload.php';

$driver = (static fn (stdClass $job): array => require $job->driver)($job);
$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
$answers = [];
foreach (json_decode((string) file_get_contents($job->input), false, 512, JSON_THROW_ON_ERROR)->cases as $case) {
    try {
        $op = $driver['ops'][$case->op] ?? throw new LogicException("no op {$case->op}");
        $answer = ['id' => $case->id, 'ok' => $op($case->args)];
        json_encode($answer, $flags);
    } catch (Throwable $e) {
        $answer = ['id' => $case->id, 'error' => $driver['error']($e) ?? 'unexpected: '.$e::class.': '.$e->getMessage()];
    }
    $answers[] = $answer;
}

$vendor = str_replace('\\', '/', (string) realpath($job->project.'/vendor/particle-academy')).'/';
$loaded = array_values(array_filter(array_map(static fn (string $f): string => str_replace('\\', '/', $f), get_included_files()),
    static fn (string $f): bool => stripos($f, $vendor) === 0 || str_contains($f, '/particle-academy/')));

file_put_contents($job->out, json_encode(['runtime' => 'php '.PHP_VERSION, 'answers' => $answers, 'loaded_files' => $loaded], $flags | JSON_PRETTY_PRINT));
