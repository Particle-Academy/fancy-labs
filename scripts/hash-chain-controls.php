<?php

declare(strict_types=1);

/**
 * Offline, zero-paid checker proof. Never installs or credits a control copy.
 * php scripts/hash-chain-controls.php <verified-host> <capture-job.json> <new-output-directory>
 */

use LabHashChain\Checks;
use LabHashChain\Command;
use LabHashChain\Provenance;

[$source, $input, $output] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if (! is_dir($source) || ! is_file($input) || $output === '' || file_exists($output)) {
    throw new RuntimeException('Expected a verified host, its public job file and a new output directory.');
}
require $source.'/vendor/autoload.php';
$original = json_decode(file_get_contents($input), true, flags: JSON_THROW_ON_ERROR);
$candidate = $original['candidate'];
Provenance::installed($source, $candidate);
mkdir($output, 0777, true);
$normal = static fn (string $path): string => PHP_OS_FAMILY === 'Windows' ? strtolower(str_replace('\\', '/', $path)) : str_replace('\\', '/', $path);
$sourceRoot = $normal((string) realpath($source));
$outputRoot = $normal((string) realpath($output));
if ($sourceRoot === $outputRoot || str_starts_with($outputRoot, $sourceRoot.'/') || str_starts_with($sourceRoot, $outputRoot.'/')) {
    throw new RuntimeException('The control copies must be outside their source host.');
}
$copy = static function (string $from, string $to) use (&$copy, $normal): void {
    if ($normal((string) realpath($from)) !== $normal($from) || is_link($from)) {
        throw new RuntimeException('Control copies refuse linked source paths.');
    }
    mkdir($to, 0777, true);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry) {
        $path = $entry->getPathname();
        if (is_link($path) || $normal((string) realpath($path)) !== $normal($path)) {
            throw new RuntimeException('Control copies refuse junctions and file links.');
        }
        if ($entry->isDir()) {
            $copy($path, $to.'/'.$entry->getFilename());
        } elseif (! copy($path, $to.'/'.$entry->getFilename())) {
            throw new RuntimeException('Cannot preserve an independent control file.');
        }
    }
};
$canonical = 'src/CanonicalJson.php';
$chain = 'src/HashChain.php';
$mutants = [
    'unchanged' => null,
    'sequence-check-removed' => [$chain, 'if ($seq !== $expected) {', 'if (false) {', 'deleted'],
    'link-check-removed' => [$chain, "if ((\$row['prev_hash'] ?? null) !== \$previous) {", 'if (false) {', 'broken-link'],
    'payload-comparison-removed' => [$chain, "\$ok = self::hashOf(\$previous, \$payload(\$row)) === (\$row['hash'] ?? null);", 'self::hashOf($previous, $payload($row)); $ok = true;', 'changed'],
    'stream-materialized' => [$chain, "public static function verify(iterable \$rows, callable \$payload): array\n    {", "public static function verify(iterable \$rows, callable \$payload): array\n    {\n        \$rows = iterator_to_array(\$rows);", 'streaming'],
    'empty-object-becomes-list' => [$canonical, 'if ($value instanceof stdClass) {', 'if ($value instanceof stdClass && get_object_vars($value) === []) return []; if ($value instanceof stdClass) {', 'intact'],
    'large-integer-loses-precision' => [$canonical, 'if ($value instanceof stdClass) {', 'if (is_int($value) && ($value > 9007199254740991 || $value < -9007199254740991)) return (float) $value; if ($value instanceof stdClass) {', 'intact'],
    'float-refusal-removed' => [$canonical, 'if (is_float($value)) {', 'if (false) {', 'refusals'],
    'strict-integer-refusal-removed' => [$canonical, 'if ($strictIntegers && is_int($value)', 'if (false && is_int($value)', 'refusals'],
];
$results = [];
foreach ($mutants as $name => $mutation) {
    $dir = $output.'/'.$name;
    mkdir($dir);
    $host = $dir.'/host';
    $copy(str_replace('\\', '/', (string) realpath($source)), $host);
    $record = $candidate;
    if ($mutation !== null) {
        [$file, $before, $after, $expected] = $mutation;
        $path = $host.'/vendor/particle-academy/fancy-hash-chain/'.$file;
        $text = file_get_contents($path);
        if (substr_count($text, $before) !== 1) {
            throw new RuntimeException('The selected source no longer matches control '.$name.'.');
        }
        file_put_contents($path, str_replace($before, $after, $text));
        $record['files'] = Provenance::files($host.'/vendor/particle-academy/fancy-hash-chain');
    }
    $run = $dir.'/capture';
    mkdir($run);
    $job = array_replace($original, ['host' => $host, 'candidate' => $record, 'run_dir' => $run,
        'postgres' => ['status' => 'unavailable', 'reason' => 'Offline package controls use SQLite; the normal native run covers PostgreSQL separately.',
            'cleanup' => ['created' => false, 'database' => null, 'dropped' => null, 'terminated_other_sessions' => false]]]);
    file_put_contents($dir.'/job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $child = Command::run([PHP_BINARY, $host.'/app/run-capture.php', $dir.'/job.json'], $dir.'/driver', $host, $job['limits'], '{}');
    $file = $run.'/hash-chain-result.json';
    $matrix = is_file($file) ? json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
    $judged = Checks::evaluate($matrix, $record, $child['exit']);
    $checks = array_column($judged['failures'], 'check');
    $complete = $child['exit'] === 0 && ($matrix['schema'] ?? null) === 'hash-chain-database-v1' && ! in_array('candidate', $checks, true);
    $pass = $name === 'unchanged' ? $judged['failures'] === [] : $complete && in_array($expected, $checks, true);
    $results[$name] = ['control_only' => true, 'passed' => $pass, 'complete_transport' => $complete, 'driver_exit' => $child['exit'], 'failed_checks' => array_values(array_unique($checks))];
    file_put_contents($output.'/CONTROLS.json', json_encode(['base_commit' => $candidate['commit'], 'no_credit_or_registry_writes' => true, 'controls' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    if (! $pass) {
        fwrite(STDERR, 'Control did not prove the expected failure: '.$name."\n");
        exit(1);
    }
}
echo json_encode(['ok' => true, 'uncorrupted_control_passed' => true, 'broken_package_copies_failed' => count($results) - 1], JSON_THROW_ON_ERROR)."\n";
