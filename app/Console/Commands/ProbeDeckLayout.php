<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DeckLayout;
use Illuminate\Console\Command;

/** Print the layout the evidence reader now sees in a written deck. */
final class ProbeDeckLayout extends Command
{
    protected $signature = 'docs:layout {path : a .pptx the lab wrote}';

    protected $description = 'Show the geometry the evidence reader extracts from a deck';

    public function handle(): int
    {
        foreach (DeckLayout::read(Artifacts::partsOf((string) $this->argument('path')))->observations() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
