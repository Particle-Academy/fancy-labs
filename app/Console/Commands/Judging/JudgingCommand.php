<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Panel\HarnessJudgeGateway;
use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Panel\RecordedJudgeGateway;
use Illuminate\Console\Command;

/**
 * Shared plumbing for the judging commands. Exit codes: 0 done (and, where a
 * verdict applies, DONE), 1 measured and not DONE, 2 refused or invalid.
 *
 * Gateways a command may use: `recorded` (replays a recording, free) and
 * `harness` (paid: prism-harness + the spend ledger, refused without
 * --approval, --answer and --cap). The fake gateway exists only in tests.
 */
abstract class JudgingCommand extends Command
{
    protected function gateway(?string $name, ?string $recording): JudgeGateway
    {
        return match ($name ?? 'recorded') {
            'recorded' => $recording === null || $recording === ''
                ? throw new PanelRefused('Refused: the recorded gateway needs --recording=<file.json>.')
                : new RecordedJudgeGateway($recording),
            'harness' => new HarnessJudgeGateway,
            default => throw new PanelRefused("Refused: unknown gateway '{$name}' (recorded or harness)."),
        };
    }

    protected function panel(?string $named, ?string $judges, ?string $builderModel, bool $allowBuilderFamily): Panel
    {
        if ($judges !== null && $judges !== '') {
            return Panel::resolve(self::list($judges), $builderModel, $allowBuilderFamily);
        }

        return Panel::named($named ?? 'default', $builderModel, $allowBuilderFamily);
    }

    /** @return list<string> */
    protected static function list(?string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $csv)), static fn ($s) => $s !== ''));
    }

    protected function cap(): ?float
    {
        $cap = $this->option('cap');

        return $cap === null || $cap === '' ? null : (is_numeric($cap) ? (float) $cap : -1.0);
    }

    protected function printGates(array $gates): void
    {
        foreach ($gates as $g) {
            $this->line(sprintf('  %s %s  %s: %s', $g['id'], $g['status'], $g['name'], $g['detail']));
        }
    }

    protected function printResult(array $result): void
    {
        foreach ($result['criteria'] as $id => $c) {
            if (! $c['applicable']) {
                $this->line(sprintf('  %-4s %-28s n/a (%s)', $id, $c['name'], implode(', ', $c['flags'])));

                continue;
            }
            $this->line(sprintf('  %-4s %-28s %s  alpha %s  %s%s', $id, $c['name'], $c['score'] === null ? '-' : number_format($c['score'], 3),
                $c['alpha'] === null ? '-' : number_format($c['alpha'], 3), $c['reliable'] ? 'reliable' : 'UNRELIABLE',
                $c['needs_human_review'] ? '  HUMAN REVIEW' : '').($c['flags'] ? '  ['.implode(', ', $c['flags']).']' : ''));
        }
        $this->line('Q '.($result['q'] === null ? '-' : number_format($result['q'], 4)).'  excluded: '.(implode(', ', $result['params']['excluded'] ?? []) ?: 'none'));
        $this->line('Verdict: '.($result['verdict'] === 'DONE' ? 'DONE' : 'NOT DONE').' (gates '.($result['gates_pass'] ? 'all pass' : 'not all pass').')');
    }
}
