<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

final class TradingCoreBrief
{
    public static function get(): array
    {
        return ['slug' => TradingCoreRunner::REFERENCE, 'title' => 'Trading core: exact decimal, order and position consumer',
            'brief' => 'Install the selected packed fancy-trading-js candidate in an isolated plain Node host and import its public root. With fixed timestamps and no network or model calls: round-trip decimal money, add 0.10 and 0.20, and refuse a floating amount and a missing scale. Submit a human intent; refuse an unapproved agent intent and a different-order approval; permit a matching approval. Apply cumulative PendingNew, New, PartiallyFilled and Filled reports and repair a dropped-report gap. Refuse a wrong order id and an illegal terminal transition. Preserve the first executable timestamp, detect reconciliation disagreement and compute the weighted price for 1@10 plus 2@20. Buy2@10+2@20 then sell2@30: FIFO/average/LIFO realise40.00/30.00/20.00 with remaining averages20.00/15.00/10.00. Buy1000@10.00+2000@10.01 then sell3000@10.01: all three realise10.00, without using a rounded display average. Display1@10+2@20 as16.67 at2decimals and16.666667 at6. One inverse full close100@100+100@200 then sell200@200 realises0.50000000 for each basis. A linear flip buy2@10 then sell3@20 realises20.00, opens short1@20 and has5.00 unrealised at15. This is not venue, UI order-book, strategy or general inverse-contract parity coverage.',
            'structural' => 'Seven independent checks of raw public-API observations. Credit needs the exact selected retained artifact, both installed npm ledgers, every installed file, original job/result/exit receipts and native own-function execution after module startup. Recheck the current selection and bytes before persisting credit. Imports, dependency probes, released substitutions, partial drivers and non-zero exits never earn credit. Preserve predecessor selections through the existing exact-restore path.',
            'semantic' => ''];
    }
}
