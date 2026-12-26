<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use LabInbox\Inbox;

/*
| The `connector-forward` benchmark's PHP twin driver: the PHP Inbox host
| (the host's LabInbox\Inbox, which calls ParticleAcademy\Connectors\Forward),
| loaded through the host's own Composer autoloader exactly as a consumer's
| code loads it, driven through every scenario. The TypeScript twin
| (drive.mjs) runs the same scenarios through the Node Inbox host.
|
|   php -d auto_prepend_file=<recorder> lanes/connector-forward/drive.php <job.json>
|
| job: {"scenarios", "corpus", "host", "database", "out"}
|
| Per scenario it records what the host STORED (read back from its SQLite
| file), the parse the host acted on, and how long receive() took. A value
| larger than 4 KB is recorded by its canonical JSON's sha256 and length only;
| every value is digested the same way as drive.mjs digests it, which is what
| cross-twin parity compares.
*/

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 512, JSON_THROW_ON_ERROR);
$name = 'particle-academy/fancy-connector-core';
$limit = 4096;
$out = ['twin' => 'php', 'versions' => [], 'results' => [], 'errors' => []];

/** Keys sorted at every level; strings as JSON.stringify writes them. */
$canonical = static function (mixed $value) use (&$canonical): string {
    if (is_array($value) && array_is_list($value)) {
        return '['.implode(',', array_map($canonical, $value)).']';
    }
    if (is_array($value)) {
        ksort($value, SORT_STRING);
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = json_encode((string) $k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR).':'.$canonical($v);
        }

        return '{'.implode(',', $parts).'}';
    }

    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
};

$digest = static function (array $value) use ($canonical, $limit): array {
    $json = $canonical($value);

    return ['sha256' => hash('sha256', $json), 'bytes' => strlen($json), 'value' => strlen($json) > $limit ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
};

/** null | string | [part...] (one line) | {lines, eol, times}; a part is a string or {repeat, count}. */
$text = static function (mixed $spec) use (&$text): ?string {
    if ($spec === null || is_string($spec)) {
        return $spec;
    }
    if (array_is_list($spec)) {
        return implode('', array_map(static fn (mixed $p): string => is_string($p) ? $p : str_repeat((string) $p['repeat'], (int) $p['count']), $spec));
    }
    $eol = ($spec['eol'] ?? 'lf') === 'crlf' ? "\r\n" : "\n";
    $block = implode($eol, array_map($text, $spec['lines']));

    return isset($spec['times']) ? str_repeat($block.$eol, (int) $spec['times']) : $block;
};

$inbound = static function (array $s) use ($job, $text): array {
    $i = $s['inbound'];
    $base = ['key' => $s['id'], 'from' => $i['from'], 'subject' => $i['subject'] ?? null, 'date' => $i['date'] ?? null];
    if (isset($i['eml'])) {
        $raw = file_get_contents($job['corpus'].'/'.$i['eml'].'/message.eml');
        if ($raw === false) {
            throw new RuntimeException("no corpus message {$i['eml']}");
        }

        return $base + ['raw' => $raw];
    }

    return $base + ['text' => $text($i['text'] ?? null), 'html' => $text($i['html'] ?? null)];
};

try {
    require $job['host'].'/vendor/autoload.php';
    $out['versions'][$name] = InstalledVersions::isInstalled($name) ? InstalledVersions::getPrettyVersion($name) : null;
    // The release the installed tree says it is: the first version heading of its own changelog.
    $changelog = (string) @file_get_contents($job['host'].'/vendor/'.$name.'/CHANGELOG.md');
    $out['versions']['release'] = preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', $changelog, $m) === 1 ? $m[1] : null;
    @unlink($job['database']);
    $inbox = new Inbox($job['database'], $doc['known_users']);

    foreach ($doc['scenarios'] as $s) {
        try {
            $message = $inbound($s);
        } catch (Throwable $e) {
            $out['errors'][] = "{$s['id']}: the inbound message could not be built: ".$e->getMessage();

            continue;
        }
        $t0 = hrtime(true);
        try {
            ['record' => $record, 'forward' => $forward] = $inbox->receive($message);
            $ms = (int) round((hrtime(true) - $t0) / 1e6);
            $r = $digest($record);
            $f = $digest($forward);
            $out['results'][$s['id']] = array_filter(['outcome' => 'ok', 'ms' => $ms, 'record' => $r['value'], 'record_sha256' => $r['sha256'], 'record_bytes' => $r['bytes'],
                'forward' => $f['value'], 'forward_sha256' => $f['sha256'], 'forward_bytes' => $f['bytes']], static fn (mixed $v): bool => $v !== null);
        } catch (Throwable $e) {
            $out['results'][$s['id']] = ['outcome' => 'error', 'ms' => (int) round((hrtime(true) - $t0) / 1e6), 'error' => ['class' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]];
        }
    }
    unset($inbox);
} catch (Throwable $e) {
    $out['errors'][] = 'the driver failed: '.$e::class.': '.$e->getMessage();
}

file_put_contents($job['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
exit($out['errors'] === [] ? 0 : 1);
