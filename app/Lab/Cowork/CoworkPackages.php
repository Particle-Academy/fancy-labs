<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

/**
 * Where the `cowork` benchmark reads each package it loads.
 *
 * | repo | from | installed by |
 * |---|---|---|
 * | fancy-cowork-php | a source tree the Laravel HOST requires through a Composer path repository | `lab:install-candidate fancy-cowork-php <sha>` |
 * | agent-integrations | the packed tarball in the kit site project's candidates | `lab:install-candidate agent-integrations <sha> --into=site-project` |
 * | fancy-query | the same | `lab:install-candidate fancy-query <sha> --into=site-project` |
 * | fancy-cowork-js | a packed tarball the NODE host project installs (CoworkNodeHost), cowork-node-v1 only | `lab:install-candidate fancy-cowork-js <sha>` |
 * | fancy-cowork-py | a virtualenv of its own, which the PYTHON host runs from, cowork-python-v1 only | `lab:install-candidate fancy-cowork-py <sha>` |
 * | fancy-sockets / fancy-ws | packed tarballs in an isolated socket host, measured during requests | `lab:install-candidate <repo> <sha>` |
 *
 * Why the npm two come from the site project and not from a map of their own:
 * agent-integrations is ALSO certified by the human-plus-copilot benchmark,
 * which loads it from the kit site host. A certificate needs every covering
 * benchmark green at one commit, so both benchmarks must read the SAME
 * candidate record. Mapping it here would re-route `lab:install-candidate
 * agent-integrations` away from the kit host and leave copilot measuring the
 * published release. One install serves both, and the lab's own package.json
 * and node_modules are never touched.
 *
 * The backend and socket packages below are routed by CandidateInstaller;
 * none is installed into the lab's shared dependencies. fancy-cowork-js is
 * packed only (`target` fixture, SidecarCandidates::pack): the Node host project
 * installs the tarball itself, so the lab's own node_modules is never touched. Nothing is declared: what a run
 * covers is derived from what it loaded (UsedPackages).
 */
final class CoworkPackages
{
    /** Retained backend artifacts and optional socket selections for private hosts. */
    private const HOST = [
        'fancy-cowork-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cowork', 'target' => 'host'],
        'fancy-cowork-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-cowork', 'target' => 'fixture'],
        'fancy-cowork-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-cowork', 'target' => 'venv'],
        'fancy-sockets' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-sockets', 'target' => 'fixture'],
        'fancy-ws' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-ws', 'target' => 'fixture'],
    ];

    /** Read from the kit site project's candidates (KitSiteHost::candidates()). */
    public const SITE_PROJECT = [
        'agent-integrations' => '@particle-academy/agent-integrations',
        'fancy-query' => '@particle-academy/fancy-query',
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string}> */
    public static function all(): array
    {
        return self::HOST;
    }

    /** @return array{ecosystem:string, name:string, target:string}|null */
    public static function find(string $repo): ?array
    {
        return self::HOST[$repo] ?? null;
    }
}
