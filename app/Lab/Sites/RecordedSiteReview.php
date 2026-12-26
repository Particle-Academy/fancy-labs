<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** A saved verdict is usable only with its three preserved, measured PNGs. */
final class RecordedSiteReview
{
    public static function fromLane(array $lane): SiteVerdict
    {
        $report = $lane['report'];
        $site = $report['site'] ?? null;
        $captures = $report['captures'] ?? null;
        if (! is_array($site) || ($site['judged'] ?? null) !== true || ! is_array($captures)
            || array_column($captures, 'width') !== [375, 768, 1280] || count($captures) !== 3
            || ! is_array($site['gates_hit'] ?? null) || ! array_is_list($site['gates_hit'])
            || empty($lane['stack']['guide_hash'])
            || ! is_string($site['review_model'] ?? null) || $site['review_model'] === '') {
            throw new InvalidArgumentException('Incomplete proof evidence.');
        }
        foreach ($site['gates_hit'] as $gate) {
            if (! is_string($gate) || ! in_array($gate, SiteVerdict::GATES, true)) {
                throw new InvalidArgumentException('Unknown proof gate.');
            }
        }
        foreach ($captures as $capture) {
            $path = 'site-captures/lane-'.$lane['id'].'/'.$capture['width'].'.png';
            $hash = $capture['sha256'] ?? null;
            if (! is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1
                || ! Storage::disk('local')->exists($path) || ! hash_equals($hash, hash_file('sha256', Storage::disk('local')->path($path)))) {
                throw new InvalidArgumentException('The capture is missing or changed.');
            }
            $measured = $site['measured'][$capture['width']] ?? null;
            if (! is_array($measured) || ($measured['viewportWidth'] ?? null) !== $capture['width']
                || ! is_int($measured['scrollWidth'] ?? null) || $measured['scrollWidth'] < $capture['width']) {
                throw new InvalidArgumentException('Capture measurements are missing.');
            }
        }
        $gates = array_fill_keys(SiteVerdict::GATES, false);
        foreach ($site['gates_hit'] as $gate) {
            $gates[$gate] = true;
        }
        $verdict = SiteReview::parse(['scores' => $site['dimensions'] ?? null, 'gates' => $gates,
            'defects' => $site['defects'] ?? null, 'summary' => $site['summary'] ?? null], [])->withMeasured($site['measured']);
        if (! is_numeric($site['score'] ?? null) || (float) $site['score'] !== $verdict->score() || ($site['professional'] ?? null) !== $verdict->professional()) {
            throw new InvalidArgumentException('Stored score disagrees with its dimensions and measured gates.');
        }

        return $verdict;
    }
}
