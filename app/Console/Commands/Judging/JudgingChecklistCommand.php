<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Checklist\ChecklistStore;
use RuntimeException;

final class JudgingChecklistCommand extends JudgingCommand
{
    protected $signature = 'judging:checklist {brief : a -kit-v1 brief slug}
        {--new-version : derive again from the brief file as a new version}
        {--reviewed-by= : record that a person reviewed the current version}';

    protected $description = 'Freeze (once) and show a brief\'s checklist; record a human review (0 ok, 2 refused)';

    public function handle(): int
    {
        $store = new ChecklistStore;
        try {
            $c = $store->freeze((string) $this->argument('brief'), null, (bool) $this->option('new-version'));
            if ($this->option('reviewed-by')) {
                $store->markReviewed($c['slug'], $c['version'], (string) $this->option('reviewed-by'));
                $c = $store->current($c['slug']);
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line("{$c['slug']} v{$c['version']}  {$c['digest']}  ".($c['reviewed_by'] ? "reviewed by {$c['reviewed_by']}" : 'unreviewed (derived by code)'));
        foreach ($c['items'] as $i) {
            if ($i['kind'] !== 'context') {
                $this->line(sprintf('  %-34s %-10s %s', $i['id'], $i['kind'], $i['text']));
            }
        }

        return self::SUCCESS;
    }
}
