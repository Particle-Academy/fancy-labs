<?php

declare(strict_types=1);

namespace App\Lab\ChartMail;

final class ChartMailBrief
{
    public const SLUG = 'chart-image-mail-v1';

    public static function get(): array
    {
        return ['slug' => self::SLUG, 'title' => 'Chart images: queued Laravel mail and numeric fallbacks',
            'brief' => 'An isolated Laravel application queues six mails into its private SQLite database. A separate queue worker uses fancy-cms ChartImage with fine-print. Draw a chart and a dataset.source/encode echart with bars and a line, an actual missing measurement, invented labels and numbers. Embed the PNG inline with alt text and always retain the original numbers as an HTML table. Unsupported gauge and Arabic text return the exact refusal reason; pixel and point limits refuse before drawing while the table mail still sends.',
            'structural' => 'Independently decode both PNGs with GD. Check width times density, bar-height ratios, retained category gap and a missing line segment without zero substitution. Inspect actual MessageSent MIME for inline CID, exact PNG bytes, alt, CSS size and every original table cell. All six jobs must drain from the database in a separate worker without failed jobs. Recheck both Composer ledgers, selected source bytes and the actual loaded operation files. A release cannot earn a selected commit\'s credit. Preserve PNGs and MIME as run artifacts.',
            'semantic' => 'Deterministic consumer checks only: zero models, no browser, no external mail transport.'];
    }
}
