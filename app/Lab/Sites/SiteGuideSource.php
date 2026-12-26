<?php

declare(strict_types=1);

namespace App\Lab\Sites;

interface SiteGuideSource
{
    public function current(): SiteGuideVersion;
}
