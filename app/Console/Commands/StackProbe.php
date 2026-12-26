<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Docs\DocTools;
use App\Lab\Docs\Stack;
use Illuminate\Console\Command;

/** Print the stack the lab would record for each kind, without running one. */
final class StackProbe extends Command
{
    protected $signature = 'docs:stack';

    protected $description = 'Show the package versions a run would be attributed to';

    public function handle(): int
    {
        foreach (DocTools::KINDS as $kind) {
            $this->line("== {$kind}");
            $this->line(json_encode(Stack::capture($kind), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
