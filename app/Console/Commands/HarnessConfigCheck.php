<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Prism\Harness\Contracts\ContextRecall;
use Prism\Harness\Contracts\EvictionSink;

/** Prints the harness settings that are easy to believe and hard to see. */
final class HarnessConfigCheck extends Command
{
    protected $signature = 'harness:check';

    protected $description = 'Show the context bound and the modes the lab publishes';

    public function handle(): int
    {
        $this->line('keep_recent: '.var_export(config('prism-harness.context.keep_recent'), true));
        $this->line('recall_budget: '.var_export(config('prism-harness.context.recall_budget'), true));

        $modes = config('prism-harness.agent.modes', []);
        $this->line('modes: '.implode(', ', array_keys($modes)));
        $this->line('overseer tools: '.json_encode($modes['overseer']['tools'] ?? null));

        foreach ([EvictionSink::class, ContextRecall::class] as $c) {
            $this->line(class_basename($c).' -> '.(app()->bound($c) ? get_class(app($c)) : 'NOT BOUND'));
        }

        return self::SUCCESS;
    }
}
