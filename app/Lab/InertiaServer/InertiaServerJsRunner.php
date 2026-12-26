<?php

declare(strict_types=1);

namespace App\Lab\InertiaServer;

use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use RuntimeException;

/**
 * The npm package on a real node:http host. Same driver, browser client and
 * protocol checks as the Python package, plus the Inertia 3 props only this one
 * has (InertiaServerJsChecks).
 *
 * The host uses the package's Fetch core. Its Express and Fastify shims are not
 * exercised: the lab has neither framework, and a stand-in would prove nothing
 * the package's own suite does not.
 */
class InertiaServerJsRunner extends InertiaServerRunner
{
    public const REFERENCE = 'inertia-server-js-v1';

    public const SLUG = 'fancy-inertia-server-js-v1';

    public const REPO = InertiaServerPackages::NODE_REPO;

    public const MUST_LOAD = [self::REPO];

    public const SCHEMA = 'flabs.node-behaviour.v1';

    protected const HOST = 'Node';

    /** The retained npm environment, its bytes checked against what was installed. */
    protected function environment(FixtureRuntime $runtime): string
    {
        return $runtime->npmBase(static::REPO);
    }

    protected function hostCommand(string $environment, string $job): array
    {
        return [(string) config('lab.lanes.node'), base_path('lanes/node/fixture-entry.mjs'), $environment,
            base_path('lanes/inertia-server/host.mjs'), $job, '--flabs-strict-npm'];
    }

    protected function driverOptions(): array
    {
        return ['suite' => 'node', 'client_entry' => 'client-props.jsx'];
    }

    protected function judge(array $capture): array
    {
        return InertiaServerJsChecks::evaluate($capture);
    }

    protected function judgeHttp(array $capture): array
    {
        return InertiaServerJsChecks::evaluateHttp($capture);
    }

    /** The environment must still hold the recorded bytes after the run, not only before it. */
    protected function verify(FixtureRuntime $runtime, ?array $report): void
    {
        $runtime->npmBase(static::REPO);
    }

    protected function loaded(?array $report, array $used): array
    {
        return ['loaded_npm' => $report === null ? [] : array_column($used, 'name'), 'coverage' => ['node' => $report, 'used' => $used]];
    }

    /** Credit only package functions that ran while a request was served, from the installed candidate's own bytes. */
    public static function measured(?array $report, array $selected): array
    {
        $package = InertiaServerPackages::find(static::REPO);
        $base = realpath((string) ($selected['path'] ?? '').'/runtime');
        if ($report === null || ($report['schema'] ?? null) !== self::SCHEMA || $base === false || ! is_string($report['environment'] ?? null)
            || realpath($report['environment']) !== $base || ($selected['kind'] ?? null) !== InertiaServerPackages::candidateKind(static::REPO)
            || ($selected['ecosystem'] ?? null) !== $package['ecosystem'] || ($selected['name'] ?? null) !== $package['name']) {
            throw new RuntimeException('The Node execution is outside the selected candidate environment.');
        }
        if (($report['complete'] ?? null) !== true || ! is_int($report['requests'] ?? null) || $report['requests'] < 1) {
            throw new RuntimeException('The Node execution measurement is missing or incomplete; import fallback refused.');
        }
        $safe = new SafePaths($base.'/node_modules/'.$package['name']);
        $files = $report['files'] ?? null;
        $calls = 0;
        if (! is_array($files) || $files === [] || ! array_is_list($files) || count(array_unique(array_column($files, 'path'))) !== count($files)) {
            throw new RuntimeException('The Node execution names no package source.');
        }
        foreach ($files as $file) {
            $path = $file['path'] ?? null;
            if (! is_string($path) || $safe->contained($path) === null || ! is_file($path)) {
                throw new RuntimeException('Node code loaded outside the selected package; candidate credit refused.');
            }
            if (($file['sha256'] ?? null) !== hash_file('sha256', $path)) {
                throw new RuntimeException('The Node source that ran differs from the installed candidate bytes.');
            }
            foreach ((array) ($file['functions'] ?? []) as $function) {
                $calls += is_int($function['calls'] ?? null) ? max(0, $function['calls']) : 0;
            }
        }
        if ($calls < 1) {
            throw new RuntimeException('The package was imported, but none of its functions ran while a request was served.');
        }
        $used = UsedPackages::fromLabNpm($base, [$package['name']], [static::REPO => $selected]);
        if (count($used) !== 1 || $used[0]['repo'] !== static::REPO || $used[0]['reference'] === null
            || $used[0]['reference'] !== ($selected['commit'] ?? null) || $used[0]['version'] !== ($selected['version'] ?? null)) {
            throw new RuntimeException('The executed Node package does not prove the exact selected candidate commit and version.');
        }

        return $used;
    }
}
