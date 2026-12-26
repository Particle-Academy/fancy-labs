<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

final class TerminalPackages
{
    public const ROLES = ['host' => 'fancy-term-host', 'pty' => 'fancy-pty'];

    public const KINDS = ['host' => 'terminal-host', 'pty' => 'terminal-pty'];

    public const DEFAULT_PARSER = ['sizes' => [2048, 4096, 8192], 'rounds' => 5, 'calibration_us' => 50000,
        'max_iterations' => 32768, 'warmup_calls' => 8, 'safety_cpu_us' => 30000000, 'timeout_ms' => 60000, 'growth_max' => 2.6];

    public static function parserLimits(): array
    {
        $limits = [];
        foreach (self::DEFAULT_PARSER as $key => $default) {
            $limits[$key] = config('lab.terminal.parser_'.$key, $default);
        }
        if (TerminalParser::normalise($limits) === null) {
            throw new \RuntimeException('Invalid configured terminal parser limits.');
        }

        return TerminalParser::normalise($limits);
    }

    public static function focus(string $kind): ?string
    {
        $role = array_search($kind, self::KINDS, true);

        return $role === false ? null : $role;
    }

    public static function limits(): array
    {
        $defaults = ['timeout_ms' => 20000, 'poll_ms' => 25, 'max_bytes' => 65536, 'max_resize_probes' => 10,
            'max_command_bytes' => 128, 'max_requests' => 20, 'max_coverage_files' => 64,
            'max_coverage_bytes' => 16777216, 'max_functions' => 200000, 'max_startup_files' => 64];
        $limits = [];
        foreach ($defaults as $name => $default) {
            $limits[$name] = (int) config('lab.terminal.'.$name, $default);
            if ($limits[$name] < 1) {
                throw new \RuntimeException('Invalid terminal driver bound: '.$name.'.');
            }
        }

        return $limits + ['parser' => self::parserLimits()];
    }

    public static function all(): array
    {
        $packages = [];
        foreach (self::ROLES as $repo) {
            $packages[$repo] = ['ecosystem' => 'npm', 'name' => '@particle-academy/'.$repo,
                'target' => 'fixture', 'runtime' => 'node'];
        }

        return $packages;
    }

    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }

    public static function config(): array
    {
        return ['root' => (string) config('lab.terminal.root', storage_path('app/terminal')),
            'max_packed_files' => (int) config('lab.terminal.max_packed_files', 4096),
            'max_packed_bytes' => (int) config('lab.terminal.max_packed_bytes', 128 * 1024 * 1024),
            'build_timeout_seconds' => (int) config('lab.terminal.build_timeout_seconds', 180),
            'capture_timeout_seconds' => (float) config('lab.terminal.capture_timeout_seconds', 180),
            'max_receipt_bytes' => (int) config('lab.terminal.max_receipt_bytes', 2 * 1024 * 1024)];
    }
}
