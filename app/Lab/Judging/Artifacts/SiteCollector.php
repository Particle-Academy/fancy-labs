<?php

declare(strict_types=1);

namespace App\Lab\Judging\Artifacts;

/** Serve a site, inspect it, measure the gates, and leave the artifact pack in `$dir`. Calls no model. */
interface SiteCollector
{
    /**
     * @param  array<string,mixed>  $site  site.json (+ `media`)
     * @param  array<string,mixed>  $brief  a KitBriefs entry
     * @return array{collection: array{served:bool, error:?string}, inspection: array<string,mixed>, measures: array<string,mixed>}
     */
    public function collect(array $site, array $brief, string $dir, ?callable $say = null): array;
}
