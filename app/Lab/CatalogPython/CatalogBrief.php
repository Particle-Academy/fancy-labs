<?php

declare(strict_types=1);

namespace App\Lab\CatalogPython;

final class CatalogBrief
{
    public static function get(): array
    {
        return ['slug' => CatalogRunner::REFERENCE, 'title' => 'Python catalog: exact money, immutable prices and checkout over HTTP',
            'brief' => 'Install the selected fancy-catalog-py commit in an isolated Python environment. Use create_catalog through its documented public API, with a consumer-owned protocol adapter that reaches a fake Stripe over real loopback HTTP. Convert decimal USD, JPY and KWD amounts exactly; refuse floats and excess precision. Create and sync a product and recurring price, reprice by archiving and replacing, then update metadata without replacement. Keep the lookup key transferred and local identities linked. Open subscription and one-time checkout with the correct mode, price, quantity and invoice creation. A tiered price has no unit amount, and its HTTP payload omits the field. Refuse unsynced or wrong-type checkout before HTTP. Preserve raw outgoing requests and native own-code execution evidence at the selected commit. Stop the owned HTTP stand-in and fail on partial output or non-zero exit. No model or external Stripe service is called.',
            'structural' => 'Independent checks of money values and raw HTTP requests, including immutable-price ordering and negative controls. Exact candidate source and installed environment, measured own functions and original receipts must agree before commit credit.',
            'semantic' => ''];
    }
}
