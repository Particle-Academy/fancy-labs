<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

/**
 * Where the `agent-chat` benchmark reads each package it loads, keyed by repo.
 *
 * | repo | goes to | installed by |
 * |---|---|---|
 * | fancy-chat-php | a source tree the Laravel HOST requires through a Composer path repository | `lab:install-candidate fancy-chat-php <sha>` |
 * | fancy-chat-js | a tarball packed from the commit, installed only into the fixture project | `lab:install-candidate fancy-chat-js <sha>` |
 * | fancy-chat-ui | the same, for the browser app | `lab:install-candidate fancy-chat-ui <sha>` |
 * | prism-graph | an optional retained knowledge-store source for a derived host | `lab:install-candidate prism-graph <sha> --as=<version>` when unversioned |
 *
 * The three required chat packages follow fancy-chat-php 0.2.0 absorbing
 * fancy-chat-prism-php (its Harness backend and knowledge bridge); prism-graph
 * stays optional. None is a lab dependency. `target: fixture` keeps
 * the lab's own node_modules untouched (an `npm install --no-save` there would
 * prune every other --no-save candidate). Nothing is declared: what a run
 * covers is derived from what it loaded (UsedPackages).
 */
final class AgentChatPackages
{
    /** @var array<string, array{ecosystem:string, name:string, target:string}> */
    private const PACKAGES = [
        'fancy-chat-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-chat-php', 'target' => 'host'],
        'fancy-chat-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-chat-js', 'target' => 'fixture'],
        'fancy-chat-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-chat-ui', 'target' => 'fixture'],
        'prism-graph' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/prism-graph', 'target' => 'optional-host'],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /** @return list<string> the repos routed to the host */
    public static function hostRepos(): array
    {
        return array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === 'host'));
    }

    /** @return list<string> the repos packed for the fixture */
    public static function fixtureRepos(): array
    {
        return array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === 'fixture'));
    }
}
