<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Docs\ReferenceDocuments;
use DarkSlide\Agent as DarkSlideAgent;
use Illuminate\Console\Command;

final class ProbeReferenceDeck extends Command
{
    protected $signature = 'docs:probe-reference-deck {which=premium}';

    protected $description = 'Write a reference deck and print where its shapes actually land';

    public function handle(): int
    {
        $which = (string) $this->argument('which');
        $schema = $which === 'plain' ? ReferenceDocuments::plain('deck') : ReferenceDocuments::premium('deck');
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR."ref-{$which}-".bin2hex(random_bytes(3)).'.pptx';

        DarkSlideAgent::write($schema, $path);

        $zip = new \ZipArchive;
        $zip->open($path);
        $pres = (string) $zip->getFromName('ppt/presentation.xml');
        preg_match('/<p:sldSz cx="(\d+)" cy="(\d+)"/', $pres, $sz);
        $this->line("slide: {$sz[1]} x {$sz[2]} EMU");

        for ($i = 1; ($xml = $zip->getFromName("ppt/slides/slide{$i}.xml")) !== false; $i++) {
            preg_match_all('/<a:off x="(-?\d+)" y="(-?\d+)"\/><a:ext cx="(\d+)" cy="(\d+)"/', $xml, $m, PREG_SET_ORDER);
            foreach ($m as $g) {
                $this->line(sprintf('  slide%d  x=%.3f  y=%.3f  w=%.3f  h=%.3f  (fractions of slide)',
                    $i, $g[1] / $sz[1], $g[2] / $sz[2], $g[3] / $sz[1], $g[4] / $sz[2]));
            }
        }

        return self::SUCCESS;
    }
}
