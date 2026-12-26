<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitSiteHost;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** The same packed site-project candidate must reach every certification fixture. */
final class ReactFancyCandidate
{
    public const REPO = 'react-fancy';

    public const NAME = '@particle-academy/react-fancy';

    public static function selected(): ?array
    {
        $file = (new KitSiteHost)->root().'/candidates.json';
        try {
            if (! is_file($file) && (file_exists($file) || is_link($file))) {
                throw new RuntimeException('The site-project candidate state is not a readable file.');
            }
            $siteState = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
            if (! is_array($siteState) || ($siteState !== [] && array_is_list($siteState))) {
                throw new RuntimeException('Invalid site-project candidate state.');
            }
        } catch (\JsonException $error) {
            throw new RuntimeException('Cannot read the site-project candidate state; release fallback refused.', previous: $error);
        }
        $site = $siteState[self::REPO] ?? null;
        $shared = (new CandidateInstaller)->state()[self::REPO] ?? null;
        if ($site === null) {
            if ($shared !== null) {
                throw new RuntimeException('The react-fancy candidate has no packed site-project selection. Install the same commit with --into=site-project; release fallback refused.');
            }

            return null;
        }
        if (! is_array($site)) {
            throw new RuntimeException('The site-project react-fancy selection is malformed; release fallback refused.');
        }
        $candidate = self::verify($site);
        if ($shared !== null && (! is_array($shared) || strtolower((string) ($shared['commit'] ?? '')) !== $candidate['commit'])) {
            throw new RuntimeException('The shared and site-project react-fancy candidates conflict; no fixture was changed.');
        }

        return $candidate;
    }

    public static function verify(array $candidate): array
    {
        $commit = strtolower((string) ($candidate['commit'] ?? ''));
        $tarball = $candidate['tarball'] ?? null;
        if (($candidate['name'] ?? null) !== self::NAME || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1
            || ! is_string($tarball) || ! is_file($tarball) || ! is_string($candidate['integrity'] ?? null)
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $tarball, true)), $candidate['integrity'])) {
            throw new RuntimeException('The packed react-fancy candidate is missing or differs from its recorded integrity; release fallback refused.');
        }
        try {
            $archive = new PharData($tarball);
            $manifest = json_decode($archive['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException('Cannot verify the packed react-fancy manifest.', previous: $error);
        }
        if (($manifest['name'] ?? null) !== self::NAME || ! is_string($manifest['version'] ?? null)
            || ($manifest['version'] ?? null) !== ($candidate['version'] ?? null)) {
            throw new RuntimeException('The packed react-fancy name/version does not match its selection.');
        }

        return ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => self::NAME, 'commit' => $commit,
            'tarball' => $tarball, 'integrity' => $candidate['integrity'], 'version' => $manifest['version']];
    }

    public static function fingerprint(?array $candidate): ?array
    {
        return $candidate === null ? null : array_intersect_key($candidate, array_flip(['commit', 'integrity', 'version']));
    }

    public static function verifySelection(string $base, ?array $recorded): void
    {
        if (self::fingerprint($recorded) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The browser fixture peer differs from the selected react-fancy selection.');
        }
        if ($recorded !== null) {
            self::verifyInstalled($base, $recorded);
        }
    }

    /** Read back both npm ledgers before trusting the selected packed peer. */
    public static function verifyInstalled(string $base, array $candidate): void
    {
        $candidate = self::verify($candidate);
        $packageRoot = $base.'/node_modules/'.self::NAME;
        if ((new SafePaths($base))->contained($packageRoot) === null) {
            throw new RuntimeException('The selected react-fancy package leaves its fixture; packed bytes cannot be verified.');
        }
        $archive = new PharData($candidate['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $name = str_replace('\\', '/', $file->getPathname());
            if (! str_starts_with($name, $prefix) || ! $file->isFile() || $file->isLink()) {
                throw new RuntimeException('Cannot verify the packed bytes of an unsupported react-fancy archive entry.');
            }
            $relative = substr($name, strlen($prefix));
            $installed = $packageRoot.'/'.$relative;
            if ((new SafePaths($packageRoot))->contained($installed) === null || ! is_file($installed)
                || ! hash_equals(hash('sha256', $file->getContent()), (string) hash_file('sha256', $installed))) {
                throw new RuntimeException('The installed react-fancy file differs from its packed bytes: '.$relative);
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = is_file($base.'/'.$file) ? json_decode((string) file_get_contents($base.'/'.$file), true) : null;
            $package = $lock['packages']['node_modules/'.self::NAME] ?? null;
            if (! is_array($package) || ($package['integrity'] ?? null) !== $candidate['integrity'] || ($package['version'] ?? null) !== $candidate['version']) {
                throw new RuntimeException('The fixture npm ledger does not hold the selected react-fancy candidate: '.$file);
            }
        }
        $used = UsedPackages::fromLabNpm($base, [self::NAME], [self::REPO => $candidate]);
        if (count($used) !== 1 || $used[0]['reference'] !== $candidate['commit']) {
            throw new RuntimeException('The fixture did not install the selected react-fancy commit.');
        }
    }

    /** Use the selection captured by the fixture, rather than later mutable state. */
    public static function usage(string $base, array $loaded, array $state, ?array $selected): array
    {
        unset($state[self::REPO]);
        if ($selected !== null) {
            $selected = self::verify($selected);
            self::verifyInstalled($base, $selected);
            $state[self::REPO] = $selected;
        }

        return UsedPackages::fromLabNpm($base, $loaded, $state);
    }
}
