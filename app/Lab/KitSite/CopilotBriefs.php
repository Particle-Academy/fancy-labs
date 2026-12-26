<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/**
 * The `human-plus-copilot` briefs (database/data/copilot_briefs.php): an MCP
 * client driving a kit reference site through agent-integrations bridges.
 */
final class CopilotBriefs
{
    /** Bridges the kit host can mount (resources/kit-site/host/resources/js/kit/copilot.ts). */
    public const BRIDGES = ['content-reaction'];

    /** @var list<array<string,mixed>>|null */
    private static ?array $briefs = null;

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/copilot_briefs.php');
    }

    /** @return array<string,mixed> */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No copilot brief {$slug}.");
    }

    /**
     * Why a step is malformed, or an empty list. A step that checks nothing
     * would pass whatever happened, so it is refused here rather than run.
     *
     * @param  array<string,mixed>  $step
     * @return list<string>
     */
    public static function stepErrors(array $step): array
    {
        $errors = [];
        $isCall = isset($step['call']);
        $isHuman = isset($step['human']);

        if ($isCall === $isHuman) {
            $errors[] = 'a step is exactly one of `call` or `human`.';
        }
        if ($isCall && ! is_string($step['call'])) {
            $errors[] = '`call` names a tool.';
        }
        if ($isHuman) {
            foreach ((array) $step['human'] as $action) {
                if (! is_array($action) || count(array_intersect_key($action, ['click' => 1, 'press' => 1])) !== 1) {
                    $errors[] = 'a human action is one `click` or one `press`.';
                }
            }
        }
        if (array_key_exists('activity', $step) && $step['activity'] !== null
            && (! is_array($step['activity']) || ! isset($step['activity']['kind'], $step['activity']['elementId']))) {
            $errors[] = '`activity` is null (none may fire) or a target with `kind` and `elementId`.';
        }
        foreach ((array) ($step['dom'] ?? []) as $check) {
            if (! is_string($check['selector'] ?? null) || (! isset($check['count']) && ! (isset($check['attr']) && (array_key_exists('equals', $check) || isset($check['contains']))))) {
                $errors[] = 'a dom check is a `selector` with `count`, or with `attr` and `equals` or `contains`.';
            }
        }

        $checks = array_intersect_key($step, ['result' => 1, 'tools' => 1, 'activity' => 1, 'dom' => 1, 'ok' => 1]);
        if ($checks === []) {
            $errors[] = 'the step checks nothing.';
        }

        return $errors;
    }
}
