<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

final class CatalogBrief
{
    public static function get(string $kind): array
    {
        return ['slug' => CatalogRunner::REFERENCES[$kind], 'title' => ($kind === CatalogRunner::NODE_KIND ? 'Node' : 'Laravel').' catalog: exact money and Stripe HTTP lifecycle',
            'brief' => 'Install the selected catalog candidate in its own real Node or Laravel consumer. Use the public createCatalog API or Catalog facade and Eloquent models, with the Stripe SDK reaching an owned loopback HTTP stand-in. Convert decimal USD, JPY and KWD amounts exactly and refuse excess precision. Create and sync a product and recurring price. Re-sync with the locally stored amount represented as the numeric string 1999: retrieve and update metadata, never archive or create, and keep the price id. Change the amount, archive the old price before creating its replacement, and transfer its native lookup key. A tiered price sends tiers and omits unit_amount. Open both subscription and one-time checkout with their correct mode, price and quantity; one-time checkout requests an invoice. Keep raw HTTP requests, replies and own-code execution measurements at the exact selected commit. Stop the consumer and HTTP stand-in. No model calls, external Stripe requests or paid calls.',
            'structural' => 'Independent checks recompute verdicts from original HTTP requests and consumer observations. Missing or nonzero completion, changed candidate bytes, wrong dependency references, import-only evidence and missing measured sync or checkout execution fail before package credit.',
            'semantic' => ''];
    }
}
