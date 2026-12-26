<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

/**
 * Judges a `fun-lab` quest result (lanes/fun-lab/quest.php) against what the
 * use case says must happen.
 *
 * The expectations are worked out from the season itself, NOT captured from a
 * run of any version: a check whose answer came from the code under test
 * would pass whatever that code did. The season, as the driver plays it:
 *
 *   combat levels 1:0  2:100  3:200  4:400   (adept on level 3)
 *   stealth levels 1:50  2:80
 *   hero group = combat x1.0 + crafting x0.5, levels 1:0  2:254  (heroic on 2)
 *   golden-ticket: one in stock
 *
 *   2026-09-01  ada  combat 9000             (the veteran)
 *   2026-11-18  bo   combat 250 -> levels 2 and 3, adept
 *               bo   combat 1                -> nothing new
 *               bo   crafting 7              -> hero 251 + int(3.5) = 254, heroic
 *               ada  combat 1;  cy combat 100, stealth 10
 *               golden-ticket to bo (yes), then to cy (out of stock)
 *
 * so this week bo earned 258, cy 110 and ada 1, while ada's lifetime is 9001.
 *
 * The real 0.7.0 run fails exactly the checks for the defects 0.8.0 fixes;
 * tests/Feature/FunLabBenchmarkTest pins that set.
 */
final class FunLabChecks
{
    public const STEPS = [
        'candidate-loaded',
        'catalog-setup',
        'levels-crossed-in-order',
        'level-achievement-once',
        'group-xp-truncated',
        'prize-inventory',
        'weekly-board-on-earned-xp',
        'weekly-metric-board-on-earned-xp',
        'all-time-board',
        'progress-from-the-level-floor',
        'progress-never-negative',
        'opted-out-off-the-board',
        'period-board-refused-without-the-log',
        'analytics-for-one-player',
    ];

    /** Steps whose observation is compared with EXPECTED exactly. */
    public const EXPECTED = [
        'catalog-setup' => ['metrics' => 3, 'achievements' => 2],
        'levels-crossed-in-order' => ['current_level' => 3, 'levels_reached' => [
            ['metric' => 'combat', 'level' => 2, 'achievements' => []],
            ['metric' => 'combat', 'level' => 3, 'achievements' => ['adept']],
        ]],
        'level-achievement-once' => ['levels_reached' => [], 'achievements' => ['adept']],
        'group-xp-truncated' => ['total_xp' => 254, 'current_level' => 2, 'achievements' => ['adept', 'heroic']],
        'prize-inventory' => ['first' => true, 'second' => false, 'second_message' => "Prize 'golden-ticket' is out of inventory"],
        'weekly-board-on-earned-xp' => ['players' => ['bo', 'cy', 'ada'], 'period_xp' => [258, 110, 1]],
        'weekly-metric-board-on-earned-xp' => ['players' => ['bo', 'cy', 'ada'], 'period_xp' => [251, 100, 1]],
        'all-time-board' => ['players' => ['ada', 'bo', 'cy'], 'total_xp' => [9001, 258, 110]],
        'progress-from-the-level-floor' => ['current_level' => 3, 'next_level_threshold' => 400, 'progress_percentage' => 25.5],
        'progress-never-negative' => ['progress_percentage' => 0.0],
        'analytics-for-one-player' => ['bo_points_events' => 3, 'all_points_events' => 7],
    ];

    /** What each step is for, shown beside a failure. */
    private const WHY = [
        'weekly-board-on-earned-xp' => 'a weekly board must rank on XP earned this week, not on lifetime XP',
        'weekly-metric-board-on-earned-xp' => "a metric's weekly board must rank on that metric's XP earned this week",
        'progress-never-negative' => 'progress below level 1\'s own threshold must read 0%, not a negative number',
        'analytics-for-one-player' => 'analytics for one player must count that player only',
        'period-board-refused-without-the-log' => 'a period board with the event log off must be refused, not returned',
        'group-xp-truncated' => 'group XP is weighted and truncated per metric (251 + int(3.5) = 254)',
        'progress-from-the-level-floor' => 'progress is measured from the current level floor: (251 - 200) / (400 - 200)',
    ];

    /**
     * @param  array<string,mixed>  $driver
     * @return array{steps: list<array{index:int, call:string, by:string, pass:bool, problems:list<string>, text:string}>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, string $runtime = 'php', int $offset = 0): array
    {
        $observed = is_array($driver['observations'] ?? null) ? $driver['observations'] : [];
        $steps = [];
        $failures = [];

        foreach (self::STEPS as $index => $call) {
            $problems = self::problems($call, $observed, $driver, $runtime);
            $steps[] = ['index' => $offset + $index, 'call' => $call, 'by' => $runtime, 'pass' => $problems === [], 'problems' => $problems,
                'text' => json_encode($call === 'candidate-loaded' ? ['version' => $driver['version'] ?? null, 'reference' => $driver['reference'] ?? null] : ($observed[$call] ?? null), JSON_UNESCAPED_SLASHES) ?: ''];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $runtime === 'php' ? $call : "{$runtime}:{$call}", 'step' => $offset + $index, 'detail' => $problem];
            }
        }

        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => $runtime === 'php' ? 'driver' : "{$runtime}:driver", 'step' => null, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /**
     * @param  array<string,mixed>  $observed
     * @param  array<string,mixed>  $driver
     * @return list<string>
     */
    private static function problems(string $call, array $observed, array $driver, string $runtime): array
    {
        if ($call === 'candidate-loaded') {
            $version = (string) ($driver['version'] ?? '');
            $reference = strtolower((string) ($driver['reference'] ?? ''));
            $package = ['php' => 'laravel-fun-lab', 'node' => '@particle-academy/fancy-fun-lab', 'python' => 'fancy-fun-lab'][$runtime] ?? $runtime;
            if ($version === '' || $reference === '') {
                return ["the run did not record the {$package} version and commit it loaded"];
            }

            // PHP's reference is Composer's path-dist hash; the twins must name the commit itself.
            return $runtime === 'php' || preg_match('/^[0-9a-f]{40}$/', $reference) === 1 ? [] : ["{$package} reported {$reference}, not a commit"];
        }

        if (! array_key_exists($call, $observed)) {
            return ["never observed: the driver recorded nothing for {$call}"];
        }
        $got = $observed[$call];

        if ($call === 'opted-out-off-the-board') {
            $players = is_array($got['players'] ?? null) ? $got['players'] : [];
            sort($players);

            return $players === ['ada', 'bo'] ? [] : ['an opted-out player must leave the weekly board, leaving ada and bo; got '.json_encode($got['players'] ?? null)];
        }

        if ($call === 'period-board-refused-without-the-log') {
            $refused = ($got['refused'] ?? false) === true && str_contains((string) ($got['message'] ?? ''), 'event log');

            return $refused ? [] : [self::WHY[$call].'; got '.json_encode($got, JSON_UNESCAPED_SLASHES)];
        }

        $want = self::EXPECTED[$call];
        if (self::same($want, $got)) {
            return [];
        }

        return [(isset(self::WHY[$call]) ? self::WHY[$call].': ' : '').'expected '.json_encode($want, JSON_UNESCAPED_SLASHES).', got '.json_encode($got, JSON_UNESCAPED_SLASHES)];
    }

    /** Values compare as values (25.5 == 25.5, 0 == 0.0); lists in order; maps by key. */
    private static function same(mixed $want, mixed $got): bool
    {
        if (is_array($want)) {
            if (! is_array($got) || array_is_list($want) !== array_is_list($got) || count($want) !== count($got)) {
                return false;
            }
            foreach ($want as $key => $value) {
                if (! array_key_exists($key, $got) || ! self::same($value, $got[$key])) {
                    return false;
                }
            }

            return true;
        }
        if ((is_int($want) || is_float($want)) && (is_int($got) || is_float($got))) {
            return (float) $want === (float) $got;
        }

        return $want === $got;
    }
}
