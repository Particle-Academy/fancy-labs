<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

/** Recompute structural and selected-byte requirements; a driver's success flag is insufficient. */
final class TerminalChecks
{
    public static function evaluate(array $report, array $selected, string $focus, int $exit, string $runDir, ?array $parserLimits = null): array
    {
        $steps = [];
        $failures = [];
        $check = static function (string $name, bool $passed, string $detail) use (&$steps, &$failures): void {
            $steps[] = ['check' => $name, 'pass' => $passed];
            if (! $passed) {
                $failures[] = ['check' => $name, 'step' => null, 'detail' => $detail];
            }
        };
        $array = static fn ($value): array => is_array($value) ? $value : [];
        $text = static fn ($value): string => is_string($value) ? $value : '';
        $check('driver', $exit === 0 && ($report['schema'] ?? null) === 'terminal-consumer-v1'
            && in_array($focus, ['host', 'pty', 'both'], true) && ($report['focus'] ?? null) === $focus
            && ($report['external_model_calls'] ?? null) === 0 && ($report['failures'] ?? null) === [],
            'A complete zero-paid native receipt with exit 0 and the requested focus is required.');
        $required = $focus === 'both' ? ['host', 'pty'] : [$focus];
        $expectedRoles = array_keys($selected);
        $actualRoles = array_keys($array($report['packages'] ?? null));
        sort($expectedRoles);
        sort($actualRoles);
        $check('selection', $selected !== [] && array_diff($required, $expectedRoles) === []
            && array_diff($expectedRoles, array_keys(TerminalPackages::ROLES)) === [] && $expectedRoles === $actualRoles,
            'Only explicitly selected terminal roots can receive package credit.');
        foreach ($selected as $role => $candidate) {
            $candidate = $array($candidate);
            $actual = $array($array($report['packages'] ?? null)[$role] ?? null);
            $functions = $array($array($report['functions'] ?? null)[$role] ?? null);
            $count = $array($report['executed'] ?? null)[$role] ?? null;
            $valid = ($candidate['name'] ?? null) === '@particle-academy/'.(TerminalPackages::ROLES[$role] ?? 'invalid')
                && ($actual['name'] ?? null) === ($candidate['name'] ?? null)
                && is_string($candidate['commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/D', $candidate['commit']) === 1
                && ($actual['commit'] ?? null) === $candidate['commit'] && ($actual['integrity'] ?? null) === ($candidate['integrity'] ?? null)
                && is_int($count) && $count > 0 && count($functions) === $count;
            $allowed = $role === 'host' ? ['create', 'write', 'resize', 'getScrollback', 'cwdHookSpawn', 'writeShim', 'privateTempDir']
                : ['open', 'write', 'resize', 'onData', 'onExit'];
            foreach ($functions as $function) {
                $function = $array($function);
                $file = $function['file'] ?? null;
                $valid = $valid && is_string($file) && ! str_contains($file, '\\')
                    && array_intersect(explode('/', (string) $file), ['', '.', '..', 'node_modules']) === []
                    && in_array($function['name'] ?? null, $allowed, true)
                    && is_string($candidate['files'][$file] ?? null) && ($function['sha256'] ?? null) === $candidate['files'][$file]
                    && is_int($function['count'] ?? null) && $function['count'] > 0
                    && is_int($function['start'] ?? null) && $function['start'] >= 0
                    && is_int($function['end'] ?? null) && $function['end'] > $function['start'];
            }
            $check('identity-'.$role, $valid, 'The selected packed bytes and own executed function ranges were not proved.');
        }
        $live = $array($report['inprocess'] ?? null);
        $check('lifecycle', ($live['tty'] ?? null) === true && str_contains($text($live['output'] ?? null), '7006652')
            && ($live['initial'] ?? null) === ['cols' => 90, 'rows' => 30]
            && ($live['resized'] ?? null) === ['cols' => 110, 'rows' => 40] && ($live['exit'] ?? null) === 7,
            'The real terminal must deliver its command result, initial size, resize and exit code.');
        if ($focus !== 'pty') {
            $reattach = $array($report['reattach'] ?? null);
            $reattach['scrollback'] = $text($reattach['scrollback'] ?? null);
            $check('reattach', ($reattach['existing'] ?? null) === true && ($reattach['differentClient'] ?? null) === true
                && is_int($reattach['beforePid'] ?? null) && $reattach['beforePid'] > 0
                && ($reattach['afterPid'] ?? null) === $reattach['beforePid']
                && str_contains((string) ($reattach['scrollback'] ?? ''), '7006652') && ($reattach['exit'] ?? null) === 7,
                'A second client must rejoin the same terminal and replay its output and exit.');
            $shell = $array($report['shell'] ?? null);
            $temp = self::path($runDir."/owner's temp");
            $startup = $array($shell['startup_files'] ?? null);
            $inside = $startup !== [] && count(array_filter($startup, static fn ($file): bool => is_string($file)
                && ! in_array('..', explode('/', str_replace('\\', '/', $file)), true)
                && str_starts_with(self::path($file), $temp.'/'))) === count($startup);
            $check('shell-cwd', ($shell['status'] ?? null) === 'passed' && in_array($shell['shell'] ?? null, ['powershell', 'zsh', 'fish'], true)
                && is_int($shell['command_pid'] ?? null) && $shell['command_pid'] > 0 && $inside
                && self::path($text($shell['temp_root'] ?? null)) === $temp
                && self::path($text($shell['initial_cwd'] ?? null)) === self::path($runDir)
                && self::path($text($shell['changed_cwd'] ?? null)) === self::path($runDir."/changed directory's name")
                && ($shell['exit'] ?? null) === 0,
                'A supported real shell must write private startup files and report the changed directory; not-run is not a pass.');
            $functions = $array($array($report['functions'] ?? null)['host'] ?? null);
            foreach (['cwdHookSpawn' => 'shells.ts', 'writeShim' => 'shells.ts', 'privateTempDir' => 'private-dir.ts'] as $name => $file) {
                $measured = array_filter($functions, static fn ($row): bool => is_array($row) && ($row['name'] ?? null) === $name
                    && is_string($row['source'] ?? null) && str_ends_with($row['source'], '/src/'.$file) && ($row['count'] ?? 0) > 0);
                $check('shell-execution-'.$name, $measured !== [], 'No selected source-map execution for '.$name.' in src/'.$file.'.');
            }
        }
        if ($focus !== 'host') {
            $parser = TerminalParser::evaluate($report['parser'] ?? null, $parserLimits ?? TerminalPackages::DEFAULT_PARSER);
            $check('parser-measured', $parser['measured'], 'Complete finite CPU samples must match the captured parser limits; a safety stop is not a growth measurement.');
            $check('parser-no-spawn', $parser['no_spawn'], 'The child-process permission and real denied spawn canary must hold, with zero candidate spawn attempts.');
            if ($parser['measured']) {
                $check('parser-growth', $parser['growth'], 'Median per-call CPU must stay within the configured growth ratio at both input doublings.');
            }
            $batch = $array($report['batch'] ?? null);
            $check('ordinary-and-refused', ($batch['refused'] ?? null) === true && ($batch['ordinaryExit'] ?? null) === 0
                && str_contains($text($batch['ordinaryOutput'] ?? null), 'ordinary:plain'),
                'The refused argument and an ordinary successful script invocation are both required.');
        }
        $cleanup = $array($report['cleanup'] ?? null);
        $started = $array($cleanup['started'] ?? null);
        $check('cleanup', $started !== [] && count(array_filter($started, static fn ($pid): bool => is_int($pid) && $pid > 0)) === count($started)
            && ($cleanup['remainingOwned'] ?? null) === [] && ($focus === 'pty' || ($cleanup['pipeClosed'] ?? null) === true),
            'Every process started by this run and its private host pipe must be closed.');

        return ['steps' => $steps, 'failures' => $failures];
    }

    private static function path(string $path): string
    {
        $normal = rtrim(str_replace('\\', '/', $path), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normal) : $normal;
    }
}
