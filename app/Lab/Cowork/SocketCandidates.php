<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\Certify\RetainedNpmCandidate;
use App\Lab\Certify\UsedPackages;
use RuntimeException;

final class SocketCandidates
{
    public const PACKAGES = ['fancy-sockets' => '@particle-academy/fancy-sockets', 'fancy-ws' => '@particle-academy/fancy-ws'];

    public static function selected(): array
    {
        $root = rtrim((string) config('lab.cowork.root'), '/\\').'/candidates';
        $selected = [];
        foreach (self::PACKAGES as $repo => $name) {
            $candidate = RetainedNpmCandidate::selected($repo, $name, $root);
            if ($candidate !== null) {
                $selected[$repo] = $candidate;
            }
        }

        return $selected;
    }

    public static function fingerprint(array $selected): array
    {
        return array_map(RetainedNpmCandidate::fingerprint(...), $selected);
    }

    public static function assertCurrent(array $selected): void
    {
        if (self::fingerprint($selected) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The socket candidate selection changed during the run.');
        }
    }

    public static function usage(string $host, array $selected, array $measurement): array
    {
        self::assertCurrent($selected);
        if (($measurement['schema'] ?? null) !== 'v8-functions-v2' || ($measurement['phase'] ?? null) !== 'sockets'
            || ! is_array($measurement['sources'] ?? null) || ! is_array($measurement['packages'] ?? null)
            || ($measurement['files'] ?? null) !== count($measurement['sources'])) {
            throw new RuntimeException('The socket run has no complete request-window V8 execution evidence.');
        }
        foreach ($selected as $entry) {
            RetainedNpmCandidate::verifyInstalled($host, $entry);
            $root = realpath($host.'/node_modules/'.$entry['name']);
            $ran = false;
            foreach ($measurement['sources'] as $source) {
                if (($source['package'] ?? null) !== $entry['name']) {
                    continue;
                }
                $path = is_string($source['path'] ?? null) ? realpath($source['path']) : false;
                $owner = is_string($source['package_root'] ?? null) ? realpath($source['package_root']) : false;
                $prefix = $root === false ? '' : rtrim(str_replace('\\', '/', $root), '/').'/';
                $normal = $path === false ? '' : str_replace('\\', '/', $path);
                if ($root === false || $owner !== $root || ! str_starts_with($normal, $prefix)
                    || ($source['sha256'] ?? null) !== hash_file('sha256', $path)) {
                    throw new RuntimeException('The socket profile measured bytes outside the selected installed artifact.');
                }
                foreach ($source['functions'] ?? [] as $function) {
                    if (is_int($function['count'] ?? null) && $function['count'] > 0 && is_int($function['start'] ?? null) && is_int($function['end'] ?? null)
                        && $function['start'] >= 0 && $function['end'] > $function['start'] && $function['end'] <= filesize($path)
                        && (($function['name'] ?? '') !== '' || $function['start'] !== 0)) {
                        $ran = true;
                    }
                }
            }
            if (! $ran || ! in_array($entry['name'], $measurement['packages'], true)) {
                throw new RuntimeException('The socket run never executed the selected candidate '.$entry['name'].'. An import or version probe earns no credit.');
            }
        }

        $used = UsedPackages::projectUsage($host, $measurement['packages'])['used'];
        foreach ($selected as $repo => $entry) {
            if ((array_column($used, 'reference', 'repo')[$repo] ?? null) !== $entry['commit']) {
                throw new RuntimeException('The measured socket receipt does not identify the selected candidate commit.');
            }
        }

        return $used;
    }

    public static function verifyReceipt(array $summary, array $stack): void
    {
        $reported = array_values(array_filter((array) ($summary['used_packages'] ?? []), static fn ($entry): bool => is_array($entry) && isset(self::PACKAGES[$entry['repo'] ?? ''])));
        $receipt = $summary['socket_receipt'] ?? null;
        if (($stack['sockets'] ?? null) === SocketServer::GENIE) {
            if ($reported !== [] || $receipt !== null) {
                throw new RuntimeException('Genie socket mode cannot credit socket package execution.');
            }

            return;
        }
        $selected = self::selected();
        if ($selected === [] && $receipt === null) {
            return;
        }
        $server = SocketServer::fromConfig();
        $commit = $selected['fancy-sockets']['commit'] ?? strtolower((string) config('lab.cowork.sockets.commit'));
        if (! is_array($receipt) || ($receipt['selection'] ?? null) !== self::fingerprint($selected)
            || ($receipt['host'] ?? null) !== $server->dir() || ($receipt['server_commit'] ?? null) !== $commit
            || ! is_array($receipt['measurement'] ?? null)) {
            throw new RuntimeException('The socket selection changed before its measured usage was persisted.');
        }
        (new SocketCandidateHost($server->dir(), $commit, $selected))->verified();
        $used = self::usage($server->dir(), $selected, $receipt['measurement']);
        $expected = array_values(array_filter($used, static fn (array $entry): bool => isset(self::PACKAGES[$entry['repo']])));
        if ($reported !== $expected) {
            throw new RuntimeException('The stored socket usage differs from the verified execution receipt.');
        }
    }
}
