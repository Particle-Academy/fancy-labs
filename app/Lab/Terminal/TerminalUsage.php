<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;

/** Credit own execution in the captured project; never inspect shared modules or a new selection. */
final class TerminalUsage
{
    public static function collect(array $fixture, array $report, int $exit, string $runDir, ?array $parserLimits = null): array
    {
        (new TerminalFixture)->assertRetained($fixture);
        $selected = $fixture['selected'];
        $judged = TerminalChecks::evaluate($report, $selected, $fixture['focus'], $exit, $runDir, $parserLimits);
        if ($judged['failures'] !== []) {
            throw new RuntimeException('Terminal execution receipt refused: '.$judged['failures'][0]['detail']);
        }
        $used = [];
        foreach ($selected as $role => $entry) {
            $root = $fixture['dir'].'/node_modules/'.$entry['name'];
            $safe = new SafePaths($root);
            $sources = [];
            foreach ($report['functions'][$role] as $function) {
                $file = $function['file'];
                $path = $root.'/'.$file;
                if (preg_match('/\.(?:mjs|cjs|js)$/D', $file) !== 1 || $safe->contained($path) === null
                    || ! is_file($path) || SafePaths::isLink($path) || hash_file('sha256', $path) !== $function['sha256']) {
                    throw new RuntimeException('The terminal function source is outside the selected packed bytes.');
                }
                $source = $sources[$file] ??= mb_convert_encoding(File::get($path), 'UTF-16LE', 'UTF-8');
                $length = intdiv(strlen($source), 2);
                if ($function['end'] > $length || ($function['start'] === 0 && $function['end'] === $length)) {
                    throw new RuntimeException('Module loading or an invalid terminal function range cannot earn credit.');
                }
                $body = mb_convert_encoding(substr($source, $function['start'] * 2, ($function['end'] - $function['start']) * 2), 'UTF-8', 'UTF-16LE');
                if (! str_contains($body, $function['name'])) {
                    throw new RuntimeException('The measured terminal range does not name its own operation.');
                }
                if (isset($function['source'])) {
                    $mapPath = $path.'.map';
                    if (! isset($entry['files'][$file.'.map']) || ! is_file($mapPath)) {
                        throw new RuntimeException('The terminal shell function has no selected source map.');
                    }
                    $map = json_decode(File::get($mapPath), true, flags: JSON_THROW_ON_ERROR);
                    if (! in_array($function['source'], $map['sources'] ?? [], true)) {
                        throw new RuntimeException('The terminal shell function names an unrecorded original source.');
                    }
                }
            }
            $used[] = ['repo' => TerminalPackages::ROLES[$role], 'name' => $entry['name'], 'ecosystem' => 'npm',
                'version' => $entry['version'], 'reference' => $entry['commit']];
        }

        return $used;
    }
}
