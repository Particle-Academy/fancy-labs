<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Advisor\AdvisorProvenance;
use RuntimeException;

/** Selected bytes plus SQL-backed own execution; class loading alone earns nothing. */
final class AgentChatGraphProvenance
{
    public const OPERATIONS = ['facts', 'listSources', 'storeSource', 'textSearch'];

    public static function host(string $host, array $info, array $entry): void
    {
        if (($info['graph_candidate'] ?? null) !== $entry) {
            throw new RuntimeException('Cached graph host does not name the current selected candidate.');
        }
        foreach (['composer.json', 'composer.lock', 'graph-base.lock', 'graph-lock-difference.json', 'bootstrap/cache/packages.php'] as $file) {
            if (! is_file($host.'/'.$file) || ! is_string($info['graph_host_sha256'][$file] ?? null)
                || hash_file('sha256', $host.'/'.$file) !== $info['graph_host_sha256'][$file]) {
                throw new RuntimeException('Cached graph host constraints or lock evidence changed.');
            }
        }
        $difference = AgentChatGraphCandidate::lockDifference(self::json($host.'/graph-base.lock'), self::json($host.'/composer.lock'));
        if ($difference !== self::json($host.'/graph-lock-difference.json') || $difference !== ($info['graph_lock_difference'] ?? null)) {
            throw new RuntimeException('Cached graph lock difference does not match the resolved host.');
        }
        self::installed($host, $entry);
    }

    public static function verifyReceipt(array $summary, array $used): array
    {
        $entry = AgentChatGraphCandidate::selected();
        if ($entry === null && ! array_key_exists('graph_candidate', $summary) && ! array_key_exists('graph_provenance', $summary)) {
            return $used;
        }
        if ($entry === null || ($summary['graph_candidate'] ?? null) !== AgentChatGraphCandidate::fingerprint($entry)
            || ! is_string($summary['project_dir'] ?? null) || ! is_string($summary['run_dir'] ?? null)) {
            throw new RuntimeException('The graph selection or host changed before package usage was saved.');
        }
        $host = $summary['project_dir'];
        self::host($host, self::json($host.'/'.AgentChatHost::MARKER), $entry);
        $proof = self::execution($host, $summary['run_dir'].'/graph-execution.ndjson', $entry, (array) config('lab.agent_chat.graph_execution'));
        if (($summary['graph_provenance'] ?? null) !== $proof) {
            throw new RuntimeException('The graph execution receipt differs from the measured store operations.');
        }
        $claims = array_values(array_filter($used, static fn (array $record): bool => ($record['name'] ?? null) === AgentChatGraphCandidate::NAME));
        if (count($claims) !== 1 || ($claims[0]['reference'] ?? null) !== $entry['commit']
            || ($claims[0]['version'] ?? null) !== $entry['version'] || ($claims[0]['ecosystem'] ?? null) !== 'packagist') {
            throw new RuntimeException('The graph usage receipt does not name the selected candidate commit.');
        }

        return $used;
    }

    public static function installed(string $host, array $entry): array
    {
        $name = AgentChatGraphCandidate::NAME;
        if (($entry['name'] ?? null) !== $name || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['version'] ?? null) || ! is_string($entry['path'] ?? null) || empty($entry['files'])) {
            throw new RuntimeException('Selected graph provenance is incomplete.');
        }
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            $data = self::json($host.'/'.$file);
            $matches = array_values(array_filter($data['packages'] ?? [], static fn (array $p): bool => ($p['name'] ?? null) === $name));
            if (count($matches) !== 1 || ($matches[0]['dist']['type'] ?? null) !== 'path'
                || ($matches[0]['dist']['url'] ?? null) !== $entry['path'] || ($matches[0]['dist']['reference'] ?? null) !== $entry['commit']
                || isset($matches[0]['source']) || ltrim((string) ($matches[0]['version'] ?? ''), 'v') !== $entry['version']) {
                throw new RuntimeException('Selected graph '.$file.' does not identify the exact candidate.');
            }
        }
        $directory = realpath($host.'/vendor/'.$name);
        $vendor = realpath($host.'/vendor');
        if ($directory === false || $vendor === false || ! self::within($directory, $vendor)
            || AdvisorProvenance::files($directory) !== $entry['files']) {
            throw new RuntimeException('Selected graph installed bytes do not match its retained candidate.');
        }

        return ['commit' => $entry['commit'], 'version' => $entry['version'], 'files' => $entry['files']];
    }

    public static function execution(string $host, string $profile, array $entry, array $limits): array
    {
        self::installed($host, $entry);
        $maxBytes = (int) ($limits['bytes'] ?? 0);
        $maxEvents = (int) ($limits['events'] ?? 0);
        if ($maxBytes < 1 || $maxEvents < 1 || ! is_file($profile) || filesize($profile) > $maxBytes) {
            throw new RuntimeException('Selected graph execution profile is missing or exceeds its configured limit.');
        }
        $directory = (string) realpath($host.'/vendor/'.AgentChatGraphCandidate::NAME);
        $stream = fopen($profile, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read selected graph execution profile.');
        }
        $count = $bytes = 0;
        $operations = $files = [];
        try {
            while (($line = fgets($stream, $maxBytes + 1)) !== false) {
                $bytes += strlen($line);
                if (++$count > $maxEvents || $bytes > $maxBytes || ! str_ends_with($line, "\n")) {
                    throw new RuntimeException('Selected graph execution profile exceeds its configured limit.');
                }
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($event) || ! is_string($event['class'] ?? null) || ! is_string($event['method'] ?? null)
                    || ! is_string($event['file'] ?? null) || ! is_string($event['sha256'] ?? null)) {
                    throw new RuntimeException('Malformed selected graph execution event.');
                }
                $actual = realpath($event['file']);
                if ($actual === false || ! self::within($actual, $directory)) {
                    throw new RuntimeException('Graph execution came from outside the selected install.');
                }
                $relative = substr(str_replace('\\', '/', $actual), strlen(str_replace('\\', '/', $directory)) + 1);
                if (! isset($entry['files'][$relative]) || $event['sha256'] !== $entry['files'][$relative]
                    || hash_file('sha256', $actual) !== $entry['files'][$relative]) {
                    throw new RuntimeException('Graph executed source bytes differ from the selected candidate.');
                }
                if ($event['class'] === 'Prism\\Graph\\Storage\\PdoGraphStore' && in_array($event['method'], self::OPERATIONS, true)) {
                    $operations[$event['method']] = ($operations[$event['method']] ?? 0) + 1;
                    $files[$relative] = $event['sha256'];
                }
            }
            if (! feof($stream)) {
                throw new RuntimeException('Selected graph execution profile could not be read completely.');
            }
        } finally {
            fclose($stream);
        }
        if (array_diff(self::OPERATIONS, array_keys($operations)) !== []) {
            throw new RuntimeException('Selected graph has not executed all required store operations.');
        }
        ksort($operations);
        ksort($files);

        return ['commit' => $entry['commit'], 'version' => $entry['version'], 'operations' => $operations, 'files' => $files];
    }

    private static function within(string $file, string $directory): bool
    {
        $normalize = static fn (string $path): string => DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('\\', '/', $path)) : $path;

        return str_starts_with($normalize($file), rtrim($normalize($directory), '/').'/');
    }

    private static function json(string $file): array
    {
        if (! is_file($file) || ! is_array($data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Missing or malformed graph provenance: '.basename($file).'.');
        }

        return $data;
    }
}
