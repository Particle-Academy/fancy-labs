<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

final class FmsHttpBrief
{
    public static function get(): array
    {
        return ['slug' => FmsHttpRunner::SLUG, 'title' => 'FMS: feature middleware and serial HTTP quota consumer',
            'brief' => 'Install the selected laravel-feature-management-system Composer candidate in an isolated Laravel host. Seed two subjects and an app-owned SQLite usage table. A fixture subject adapter runs before the real RequireFeature middleware: reports allow subject one and deny subject two with no registry disclosure. A resource enabled for both subjects starts with allowance three. Read quota over HTTP, consume one app-persisted unit per separate request and observe remaining three, two, one, zero. At zero, canAccess and isEntitled stay true, canConsume is false and another consume is refused without writing. Subject two keeps three, consumes one and has two, while subject one stays at zero. Read the database counters back as three and one. This serial consumer does not cover sign-in, CSRF, billing, Fms::tryIncrement or concurrent consumption.',
            'structural' => 'Eight independent checks of raw HTTP observations. Verify the framework health endpoint and seeded database. Credit requires the exact retained candidate, matching Composer path records, all installed source bytes, original lane job/result/exit receipts and bounded run-specific post-return witnesses of FeatureManager canAccess, isEntitled, canConsume and remaining, plus both RequireFeature decisions. Verify the host observer and HTTP consumer against committed source and recheck selection at settlement. Imports, provider startup, partial drivers, released substitutions and failed checks earn no credit. No network services beyond the owned loopback host and no model calls. Preserve prior candidates and shared dependencies through exact history restoration.',
            'semantic' => ''];
    }
}
