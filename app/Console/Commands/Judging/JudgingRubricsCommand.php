<?php

declare(strict_types=1);

namespace App\Console\Commands\Judging;

use App\Lab\Judging\Rubrics\RubricCatalog;
use RuntimeException;

final class JudgingRubricsCommand extends JudgingCommand
{
    protected $signature = 'judging:rubrics';

    protected $description = 'List the website-quality rubric variants and freeze their versions (0 ok, 2 a frozen version was edited)';

    public function handle(): int
    {
        $catalog = new RubricCatalog;
        $id = (string) config('judging.rubric');
        try {
            foreach ($catalog->variants($id) as $variant) {
                $r = $catalog->freeze($id, $variant);
                $this->line("{$r->id} v{$r->version} {$r->variant}  {$r->digest}");
            }
            foreach ($catalog->get($id, $catalog->variants($id)[0])->criteria as $cid => $c) {
                $this->line(sprintf('  %-4s w=%.2f %-9s %-5s %s  [%s]', $cid, $c['weight'], $c['method'], $c['unit'], $c['name'], $c['source']));
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 2;
        }

        return self::SUCCESS;
    }
}
