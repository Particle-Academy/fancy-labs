<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use RuntimeException;

/** Expected surface refusals; database/provider errors are not model mistakes. */
final class SiteRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $revision = null)
    {
        parent::__construct(match ($reason) {
            'page_finished' => 'This page already has a frozen review revision.',
            'page_missing' => 'This sites lane has no page yet.',
            'page_unfinished' => 'This page has no frozen review revision yet.',
            'lane_missing' => 'No such sites lane.',
            'image_source_refused' => 'Use a host-supplied immutable image asset; authored image URLs and CSS fetches are refused.',
            default => 'The sites request was refused.',
        });
    }
}
