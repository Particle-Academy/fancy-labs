<?php

declare(strict_types=1);

namespace App\Lab\Cli;

/**
 * Judge one `cli` run from the driver's facts (lanes/cli/driver.mjs). Pure: no
 * process, no file. Every check is a step on the run page.
 *
 * The driver computes, BEFORE each `add`, what must happen from the served
 * registry JSON and the files already on disk (`expected`), and records what
 * the CLI printed (`observed`) and what is on disk afterwards (`disk`). This
 * class only compares them, so a wrong expectation is a driver bug to fix in
 * one place, not a judgement spread across both.
 *
 * What "the summary counts are right" means: the files listed as written are
 * exactly the closure files that were absent before the call, the printed
 * count agrees with that list, and the files listed as skipped are exactly the
 * ones that were present, each once. fancy-cli 0.9.0 failed the last of these
 * (it reported shared lib files it had just written as skipped, and counted a
 * present file once per item carrying it): the real 0.9.0 run under
 * tests/Fixtures/cli is the negative control.
 */
final class CliChecks
{
    /** Every step, in the order the run page lists them. */
    public const STEPS = [
        'help-names-the-kit',
        'init-writes-config',
        'add-simple',
        'add-shared-lib',
        'add-npm-deps',
        'add-media-channel',
        'add-flow-node',
        'rerun-keeps-edits',
        'overwrite-restores',
        'unknown-slug-fails-cleanly',
        'app-builds',
    ];

    /** The name the help text must carry (fancy-cli 0.9.1's rebrand, commit 319bd11). */
    public const KIT_NAME = 'Fancy Dev Kit';

    /**
     * @param  array<string,mixed>  $driver  the driver's result
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver): array
    {
        $failures = [];
        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => mb_substr((string) $error, 0, 1500)];
        }
        $rows = [];
        foreach ((array) ($driver['steps'] ?? []) as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $rows[$row['name']] = $row;
            }
        }

        $steps = [];
        foreach (self::STEPS as $index => $name) {
            [$problems, $text] = match ($name) {
                'help-names-the-kit' => self::help($driver),
                'init-writes-config' => self::init($driver),
                'app-builds' => self::build($driver),
                default => isset($rows[$name]) ? match ($name) {
                    'add-flow-node' => self::node($rows[$name]),
                    'unknown-slug-fails-cleanly' => self::unknown($rows[$name]),
                    default => self::add($rows[$name]),
                } : [['the driver never ran this step'], ''],
            };
            $steps[] = ['index' => $index, 'call' => $name, 'by' => 'cli', 'pass' => $problems === [], 'problems' => $problems, 'text' => $text];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $name, 'step' => $index, 'detail' => $problem];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function help(array $driver): array
    {
        $version = (array) ($driver['version'] ?? []);
        $help = (array) ($driver['help'] ?? []);
        $problems = [];
        if (($version['exit'] ?? null) !== 0) {
            $problems[] = '--version exited '.var_export($version['exit'] ?? null, true);
        }
        if (! is_string($version['expected'] ?? null) || ($version['value'] ?? null) !== $version['expected']) {
            $problems[] = "--version printed '".($version['value'] ?? '')."', not the candidate's ".($version['expected'] ?? '(unknown)');
        }
        if (($help['exit'] ?? null) !== 0) {
            $problems[] = '--help exited '.var_export($help['exit'] ?? null, true);
        }
        if (($help['names_kit'] ?? false) !== true) {
            $problems[] = '--help does not name the '.self::KIT_NAME.": '".($help['first_line'] ?? '')."'";
        }

        return [$problems, (string) ($help['first_line'] ?? '')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function init(array $driver): array
    {
        $init = (array) ($driver['init'] ?? []);
        $problems = [];
        if (($init['exit'] ?? null) !== 0) {
            $problems[] = 'init --yes exited '.var_export($init['exit'] ?? null, true);
        }
        if (($init['config_written'] ?? false) !== true) {
            $problems[] = 'init --yes wrote no readable fancy.json';
        }
        if (! is_string($init['components_dir'] ?? null) || $init['components_dir'] === '') {
            $problems[] = 'fancy.json names no components directory';
        }

        return [$problems, 'fancy.json: components in '.($init['components_dir'] ?? '?')];
    }

    /** @param array<string,mixed> $s
     * @return array{0: list<string>, 1: string} */
    private static function add(array $s): array
    {
        $e = (array) ($s['expected'] ?? []);
        $o = (array) ($s['observed'] ?? []);
        $disk = (array) ($s['disk'] ?? []);
        $run = (array) ($s['run'] ?? []);
        $problems = [];

        if (($run['exit'] ?? null) !== 0) {
            $problems[] = 'exited '.var_export($run['exit'] ?? null, true).': '.mb_substr(trim((string) ($run['stderr'] ?? '')), 0, 400);
        }
        foreach (['missing' => 'not on disk afterwards', 'differs' => 'on disk with bytes the registry did not serve', 'changed_skipped' => 'reported skipped, yet changed'] as $key => $what) {
            $list = array_values((array) ($disk[$key] ?? []));
            if ($list !== []) {
                $problems[] = count($list).' file(s) '.$what.': '.implode(', ', array_slice($list, 0, 6));
            }
        }

        $expectedWritten = self::sorted($e['written'] ?? []);
        $observedWritten = self::sorted($o['written'] ?? []);
        if ($observedWritten !== $expectedWritten) {
            $problems[] = 'listed '.count($observedWritten).' file(s) as written where '.count($expectedWritten).' were absent before the call'
                .self::diff($expectedWritten, $observedWritten);
        }
        $writtenCount = (int) ($o['written_count'] ?? 0);
        if ($writtenCount !== count($observedWritten) || $writtenCount !== count($expectedWritten)) {
            $problems[] = "printed \"Files written ({$writtenCount})\" beside a list of ".count($observedWritten).'; '.count($expectedWritten).' is right';
        }

        $expectedSkipped = self::sorted($e['skipped'] ?? []);
        $observedSkipped = array_values(array_map('strval', (array) ($o['skipped'] ?? [])));
        $skippedCount = (int) ($o['skipped_count'] ?? 0);
        if ($skippedCount !== count($expectedSkipped) || self::sorted($observedSkipped) !== $expectedSkipped) {
            $problems[] = "printed skipped {$skippedCount} file(s), listing ".count($observedSkipped).' ('.count(array_unique($observedSkipped)).' distinct), but '
                .count($expectedSkipped).' of the closure\'s files existed before the call'.self::diff($expectedSkipped, self::sorted(array_unique($observedSkipped)));
        }

        $deps = self::sorted($e['dependencies'] ?? []);
        $install = is_string($o['install'] ?? null) ? trim($o['install']) : null;
        if ($deps === [] && $install !== null) {
            $problems[] = "no item in the closure has npm dependencies, yet it printed '{$install}'";
        } elseif ($deps !== []) {
            $named = $install === null ? null : self::installed($install);
            if ($named === null) {
                $problems[] = 'printed no install command for '.implode(', ', $deps).($install === null ? '' : " (got '{$install}')");
            } elseif ($named !== $deps) {
                $problems[] = "printed '{$install}', not exactly the closure's dependencies ".implode(' ', $deps);
            }
        }

        if (($o['done'] ?? false) !== true) {
            $problems[] = 'did not finish with "Done."';
        }
        if ($expectedWritten === [] && $expectedSkipped !== [] && $deps === [] && ($o['nothing_new'] ?? false) !== true) {
            $problems[] = 'wrote nothing and did not say so ("Nothing new written")';
        }
        if (isset($s['edited']['kept']) && $s['edited']['kept'] !== true) {
            $problems[] = 'a local edit to '.$s['edited']['path'].' did not survive the re-run';
        }
        if (isset($s['edited']['restored']) && $s['edited']['restored'] !== true) {
            $problems[] = '--overwrite left the local edit to '.$s['edited']['path'].' in place';
        }

        $items = implode(', ', (array) ($e['items'] ?? []));

        return [$problems, 'add '.implode(' ', (array) ($s['names'] ?? [])).($s['overwrite'] ?? false ? ' --overwrite' : '')
            .": {$writtenCount} written, {$skippedCount} skipped, closure {$items}".($install !== null ? "; {$install}" : '')];
    }

    /** @param array<string,mixed> $s
     * @return array{0: list<string>, 1: string} */
    private static function node(array $s): array
    {
        $problems = [];
        if ((($s['run'] ?? [])['exit'] ?? null) !== 0) {
            $problems[] = 'add node exited '.var_export($s['run']['exit'] ?? null, true).': '.mb_substr(trim((string) ($s['run']['stderr'] ?? '')), 0, 400);
        }
        $expected = self::sorted($s['expected']['written'] ?? []);
        $observed = self::sorted($s['observed']['written'] ?? []);
        if ($expected === []) {
            $problems[] = 'the snapshot node has no ui or js files: nothing was measured';
        }
        if ($observed !== $expected) {
            $problems[] = 'listed '.count($observed).' node file(s) as added where the node has '.count($expected).' ui and js files'.self::diff($expected, $observed);
        }
        foreach (['missing' => 'not on disk', 'differs' => 'on disk with bytes the registry did not serve', 'php' => 'PHP vendored on a js backend'] as $key => $what) {
            $list = array_values((array) ($s['disk'][$key] ?? []));
            if ($list !== []) {
                $problems[] = count($list).' file(s) '.$what.': '.implode(', ', array_slice($list, 0, 6));
            }
        }

        return [$problems, 'add node '.implode(' ', (array) ($s['names'] ?? [])).' --backend js: '.count($observed).' file(s)'];
    }

    /** @param array<string,mixed> $s
     * @return array{0: list<string>, 1: string} */
    private static function unknown(array $s): array
    {
        $o = (array) ($s['observed'] ?? []);
        $problems = [];
        if (! is_int($o['exit'] ?? null) || $o['exit'] === 0) {
            $problems[] = 'exited '.var_export($o['exit'] ?? null, true).' for a slug the registry does not have';
        }
        if (($o['names_slug'] ?? false) !== true) {
            $problems[] = 'the error does not name the slug';
        }
        if (($o['says_not_found'] ?? false) !== true) {
            $problems[] = 'the error does not say the slug was not found';
        }
        if (($o['stack_trace'] ?? true) !== false) {
            $problems[] = 'printed a stack trace';
        }
        if (($o['tree_unchanged'] ?? false) !== true) {
            $problems[] = 'changed files in the project';
        }

        return [$problems, mb_substr(trim((string) (($s['run'] ?? [])['stderr'] ?? '')), 0, 300)];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function build(array $driver): array
    {
        $b = $driver['build'] ?? null;
        if (! is_array($b)) {
            return [['the app was never built'], ''];
        }
        $problems = [];
        if (($b['exit'] ?? null) !== 0) {
            $problems[] = 'vite build exited '.var_export($b['exit'] ?? null, true).': '.mb_substr(trim((string) ($b['output'] ?? '')), -800);
        }
        if (($b['index_html'] ?? false) !== true) {
            $problems[] = 'the build wrote no dist/index.html';
        }
        $markers = (array) ($b['markers'] ?? []);
        if ($markers === []) {
            $problems[] = 'nothing was looked for in the bundle';
        }
        foreach ($markers as $marker => $found) {
            if ($found !== true) {
                $problems[] = "the bundle does not hold {$marker}";
            }
        }

        return [$problems, 'vite build: '.count((array) ($b['assets'] ?? [])).' asset(s), holds '.implode(', ', array_keys(array_filter($markers)))];
    }

    /** The package names of an `npm install a b` / `pnpm add a b` line, sorted, or null. */
    private static function installed(string $line): ?array
    {
        $words = preg_split('/\s+/', trim($line)) ?: [];
        $verb = array_search($words[1] ?? '', ['install', 'add', 'i'], true);
        if (count($words) < 3 || $verb === false) {
            return null;
        }

        return self::sorted(array_slice($words, 2));
    }

    /** @return list<string> */
    private static function sorted(mixed $list): array
    {
        $out = array_values(array_map('strval', (array) $list));
        sort($out);

        return $out;
    }

    /** @param list<string> $expected
     * @param list<string> $observed */
    private static function diff(array $expected, array $observed): string
    {
        $extra = array_values(array_diff($observed, $expected));
        $missing = array_values(array_diff($expected, $observed));

        return ($extra === [] ? '' : '; extra: '.implode(', ', array_slice($extra, 0, 4)))
            .($missing === [] ? '' : '; missing: '.implode(', ', array_slice($missing, 0, 4)));
    }
}
