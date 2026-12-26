<?php

declare(strict_types=1);

namespace App\Lab\FlowUx;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\SiteCandidateHistory;
use RuntimeException;

/** An unpacked candidate never silently falls back to the released peer. */
final class AutoCommonCandidate
{
    public const REPO = 'fancy-auto-common';

    public static function selected(): ?array
    {
        $root = (new KitSiteHost)->root();
        $file = $root.'/candidates.json';
        if (! is_file($file) && (file_exists($file) || is_link($file))) {
            throw new RuntimeException('Cannot read the site-project candidate registry.');
        }
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
        if (! is_array($state) || ($state !== [] && array_is_list($state))) {
            throw new RuntimeException('Malformed site-project candidate registry.');
        }
        $shared = (new CandidateInstaller)->state()[self::REPO] ?? null;
        $selected = $state[self::REPO] ?? null;
        if ($selected === null) {
            if ($shared !== null) {
                throw new RuntimeException('The selected auto-common has no packed site-project artifact. Install the same commit with --into=site-project; release fallback refused.');
            }

            return null;
        }
        if (! is_array($selected) || ($selected['name'] ?? null) !== FlowUxFixture::AUTO || ($selected['kind'] ?? 'npm') !== 'npm'
            || ($shared !== null && (! is_array($shared) || ($shared['commit'] ?? null) !== ($selected['commit'] ?? null)))) {
            throw new RuntimeException('The auto-common candidate selections conflict or are malformed; refused.');
        }
        (new SiteCandidateHistory($root))->snapshot($selected);

        return array_intersect_key($selected, array_flip(['name', 'version', 'commit', 'tarball', 'integrity']));
    }
}
