<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What the Overseer has actually written, without going through the page.
 *
 * It read `overseer_drafts`, a table dropped when its tests moved into the labs,
 * so the command failed on every invocation and said nothing true. It now reads
 * the tests the Overseer drafted, where they live.
 */
final class OverseerState extends Command
{
    protected $signature = 'overseer:state';

    protected $description = 'Show the tests the Overseer drafted, their lanes, references and evicted-message counts';

    public function handle(): int
    {
        $this->line('tests drafted by the Overseer:');

        $rows = DB::table('lab_tests')->where('author', 'overseer')->orderByDesc('id')->limit(10)->get();

        if ($rows->isEmpty()) {
            $this->line('  (none)');
        }

        foreach ($rows as $row) {
            $test = LabTests::shape($row);
            $lanes = array_map(static fn (array $l): string => $l['label'], (new TestLanes)->forTest($test['id']));

            $this->line(sprintf(
                '  #%d [%s] %s lab — %s, digest %s | lanes: %s',
                $test['id'],
                $test['status'],
                $test['lab'],
                $test['title'],
                substr((string) $test['digest'], 0, 12),
                implode(', ', $lanes),
            ));
        }

        $this->line('references: '.DB::table('overseer_references')->count());
        $this->line('evicted: '.DB::table('evicted_messages')->count());

        return self::SUCCESS;
    }
}
