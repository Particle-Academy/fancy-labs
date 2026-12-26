<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Terminal\TerminalPackages;

final class TerminalParserSamples
{
    public static function good(): array
    {
        return ['status' => 'measured', 'limits' => TerminalPackages::DEFAULT_PARSER, 'iterations' => 4,
            'calibration' => [['user_us' => 10000, 'system_us' => 0, 'calls' => 1], ['user_us' => 20000, 'system_us' => 0, 'calls' => 2],
                ['user_us' => 50000, 'system_us' => 0, 'calls' => 4]],
            'no_spawn' => ['permission_enabled' => true, 'child_allowed' => false, 'canary_denied' => true,
                'canary_code' => 'ERR_ACCESS_DENIED', 'canary_permission' => 'ChildProcess', 'attempts' => 0],
            'series' => array_map(static fn (int $size, int $cpu): array => ['size' => $size,
                'samples' => array_fill(0, 5, ['user_us' => $cpu, 'system_us' => 0, 'calls' => 4])],
                [2048, 4096, 8192], [40000, 80000, 160000])];
    }
}
