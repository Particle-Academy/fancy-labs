<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\RunLaneLinks;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use RuntimeException;

final class LinkLabRuns extends Command
{
    protected $signature = 'lab:link-runs {--apply : Apply the inspected plan} {--expect= : SHA-256 from the dry run} {--test= : Scope to one test ID} {--json}';

    protected $description = 'Report or repair unambiguous missing links between run lanes and defined test lanes';

    public function handle(RunLaneLinks $links): int
    {
        try {
            $testId = $this->option('test');
            if ($testId !== null && (! ctype_digit((string) $testId) || (int) $testId < 1)) {
                throw new RuntimeException('Use a positive test ID.');
            }
            if ($testId !== null) {
                (new LabTests)->find((int) $testId);
            }
            $expected = $this->option('expect');
            if ($this->option('apply') && (! is_string($expected) || preg_match('/^[a-f0-9]{64}$/', $expected) !== 1)) {
                throw new RuntimeException('Inspect a dry run first, then use --apply --expect=<planHash>.');
            }
            $result = $links->backfill((bool) $this->option('apply'), $testId === null ? null : (int) $testId, $expected);
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } else {
                $this->table(['Mode', 'Matched', 'Linked', 'Ambiguous', 'Unmatched', 'Left'], [[$result['dryRun'] ? 'dry run' : 'applied', $result['matched'], $result['linked'], $result['ambiguous'], $result['unmatched'], $result['left']]]);
                $this->line('Plan: '.$result['planHash']);
            }

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
