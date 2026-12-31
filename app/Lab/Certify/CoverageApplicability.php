<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\AgentChat\AgentChatHost;
use App\Lab\Cowork\SocketServer;
use App\Lab\FlowUx\FlowUxFixture;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\Graph\GraphRunner;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\KitSite\KitManifest;
use App\Lab\LanguageTwins\TwinBriefs;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\Screens\ScreensRunner;
use RuntimeException;

/** A capability bound, never evidence that code ran or that a candidate passed. */
final class CoverageApplicability
{
    private array $graph;

    private array $names = [];

    private array $profiles = [];

    private array $advisor;

    public function __construct(?string $directory = null)
    {
        $directory ??= resource_path('certification');
        $this->graph = json_decode((string) file_get_contents($directory.'/package-load-graph.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
        foreach ($this->graph as $repo => $entry) {
            foreach ($entry['names'] as $name) {
                $this->names[$name['ecosystem'].':'.$name['name']] = $repo;
            }
        }
        $this->advisor = json_decode((string) file_get_contents($directory.'/advisor-runtime-loads.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    }

    public function assess(string $package, array $test, array $lanes): array
    {
        $counted = array_values(array_filter($lanes, static fn (array $lane): bool => JudgingPolicy::counts($package, $lane)));
        $available = [];
        $problems = [];
        foreach ($counted as $lane) {
            $key = json_encode([$test['id'] ?? null, $test['lab'], $test['kind'], $test['slug'], $test['must_use_kinds'] ?? [], $test['expects_pause'] ?? false, $lane], JSON_THROW_ON_ERROR);
            try {
                // Approval/uniqueness for this reference can change within a
                // request; a cached loading profile must not reuse stale eligibility.
                $roots = ($lane['reference'] ?? null) === FlowUxReference::NAME
                    ? $this->packages($test, $lane)
                    : ($this->profiles[$key] ??= $this->packages($test, $lane));
                if (in_array($package, $roots, true)) {
                    $available[] = ['runtime' => $lane['runtime'], 'builder' => $lane['builder'], 'reference' => $lane['reference'] ?? null];
                }
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return ['can_load' => $available !== [], 'lanes' => $available,
            'reason' => $available !== [] ? 'A configured lane has a reviewed code-loading path; an exact measured commit is still required.'
                : ($problems !== [] ? implode('; ', array_unique($problems))
                    : ((string) $test['kind'] === 'graph' ? 'The scripted browser records only its explicit graph/core/adapter package allowlist.'
                        : 'The configured runner and its runtime/peer dependency contract have no code-loading path for this package.'))];
    }

    private function packages(array $test, array $lane): array
    {
        $lab = $test['lab'];
        $kind = $test['kind'];
        $model = $lane['builder'] === 'model';
        if ($lab === 'flow' && $lane['runtime'] === 'node') {
            // No closure: the registry's rich-input CMS adapter is a separate opt-in.
            return [...$this->repos('npm', ($lane['reference'] ?? null) === FlowUxReference::NAME && FlowUxReference::accepts($test, $lane)
                ? [...HeadlessFlowPackages::NAMES, FlowUxFixture::AUTO] : HeadlessFlowPackages::NAMES),
                ...($model ? $this->closure(['prism-harness', 'prism-mcp', 'fancy-flow-mcp']) : [])];
        }
        if ($lab === 'flow' || $lab === 'documents' || ($lab === 'sites' && $kind === 'page')) {
            $roots = [];
            foreach (CertifiedPackages::all() as $repo => $entry) {
                if ($entry['lab'] === $lab && ($entry['kind'] === null || $entry['kind'] === $kind)
                    && ($entry['runtime'] === null || $entry['runtime'] === $lane['runtime'])
                    && (! CertifiedPackages::needsModel($entry) || $model)) {
                    $roots[] = $repo;
                }
            }
            if ($model || $lab === 'documents' || $lab === 'sites') {
                $roots[] = 'prism-harness';
            }
            if ($lab === 'flow' && $model) {
                $roots[] = 'prism-mcp';
            }
            if ($lab === 'sites') {
                $roots[] = 'prism-browser';
            }

            return $this->closure($roots);
        }
        if ($lab !== 'sites') {
            throw new RuntimeException('No code-loading contract exists for this lab.');
        }
        if (in_array($kind, ['terminal-host', 'terminal-pty'], true)) {
            return $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null
                && ($lane['reference'] ?? null) === $kind.'-v1' && ($test['slug'] ?? null) === $kind.'-v1'
                ? [$kind === 'terminal-host' ? 'fancy-term-host' : 'fancy-pty'] : [];
        }
        if ($kind === 'site') {
            if (! $model && ($lane['reference'] ?? null) !== 'kit-v1') {
                return [];
            }
        } else {
            $references = match ($kind) {
                'advisor' => ['showcase-advisor-v1'],
                'laravel-host' => LaravelHostPackages::references(),
                'inertia-server' => InertiaServerPackages::referencesFor((string) ($test['slug'] ?? '')),
                'template' => ['template-v1', 'template-builder-v1'],
                'trading-core' => ['trading-core-reference-v1'],
                'code-editor' => ['code-editor-browser-v1'],
                'react-native' => ['react-native-expo-v1'],
                'chart-mail' => ['chart-image-mail-v1'],
                default => [$kind.'-v1'],
            };
            if ($lane['builder'] !== 'reference' || ! in_array($lane['reference'] ?? null, $references, true)) {
                return [];
            }
        }
        if ($kind === 'graph') {
            // The runner filters measured packages to this exact list, not its full dependencies.
            return $this->repos('npm', GraphRunner::BROWSER_PACKAGES);
        }
        if ($kind === 'screens') {
            return $this->repos('npm', ScreensRunner::BROWSER_PACKAGES);
        }
        if ($kind === 'advisor') {
            // Includes late referral/XP listeners, not merely the classes visible before a model call.
            return array_keys($this->advisor);
        }
        if ($kind === 'trading-core') {
            return ($test['slug'] ?? null) === 'trading-core-reference-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'trading-core-reference-v1' ? ['fancy-trading-js'] : [];
        }
        if ($kind === 'flow-mcp-node') {
            return ($test['slug'] ?? null) === 'flow-mcp-node-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'flow-mcp-node-v1' ? ['fancy-flow-mcp-js'] : [];
        }
        if ($kind === 'catalog-python') {
            return ($test['slug'] ?? null) === 'catalog-python-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'catalog-python-v1' ? ['fancy-catalog-py'] : [];
        }
        if ($kind === 'features-python') {
            return ($test['slug'] ?? null) === 'features-python-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'features-python-v1' ? ['fancy-features-py'] : [];
        }
        if ($kind === 'pdf-reader-python') {
            return ($test['slug'] ?? null) === 'pdf-reader-python-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'pdf-reader-python-v1' ? ['fine-print-py'] : [];
        }
        if ($kind === 'chat-python') {
            return ($test['slug'] ?? null) === 'chat-python-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'chat-python-v1' ? ['fancy-chat-py'] : [];
        }
        if ($kind === 'catalog-laravel') {
            return ($test['slug'] ?? null) === 'catalog-laravel-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'catalog-laravel-v1' ? ['laravel-catalog'] : [];
        }
        if ($kind === 'catalog-node') {
            return ($test['slug'] ?? null) === 'catalog-node-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'catalog-node-v1' ? ['fancy-catalog-js'] : [];
        }
        if ($kind === 'tui-consumer') {
            return ($test['slug'] ?? null) === 'tui-consumer-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'tui-consumer-v1' ? ['fancy-tui'] : [];
        }
        if ($kind === 'audio-consumer') {
            return ($test['slug'] ?? null) === 'audio-consumer-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'audio-consumer-v1' ? ['fancy-audio'] : [];
        }
        if ($kind === 'pwa-lifecycle') {
            return ($test['slug'] ?? null) === 'pwa-lifecycle-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'pwa-lifecycle-v1' ? ['fancy-pwa'] : [];
        }
        if ($kind === 'screens-template') {
            return ($test['slug'] ?? null) === 'screens-template-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'screens-template-v1' ? ['fancy-template'] : [];
        }
        if ($kind === 'code-editor') {
            return ($test['slug'] ?? null) === 'code-editor-browser-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'code-editor-browser-v1' ? ['fancy-code'] : [];
        }
        if ($kind === 'react-native') {
            return ($test['slug'] ?? null) === 'react-native-expo-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'react-native-expo-v1' ? ['react-native-fancy'] : [];
        }
        if ($kind === 'devtools-panel') {
            return ($test['slug'] ?? null) === 'devtools-panel-v1' && $lane['runtime'] === 'php' && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'devtools-panel-v1' ? ['fancy-devtools'] : [];
        }
        if ($kind === 'heuristics-collector') {
            return ($test['slug'] ?? null) === 'heuristics-collector-v1' && $lane['runtime'] === 'php' && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'heuristics-collector-v1' ? ['fancy-heuristics-js'] : [];
        }
        if ($kind === 'heuristics-python') {
            return ($test['slug'] ?? null) === 'heuristics-python-v1' && $lane['runtime'] === 'php' && ($lane['model'] ?? null) === null ? ['fancy-heuristics-py'] : [];
        }
        if ($kind === 'chart-mail') {
            return ($test['slug'] ?? null) === 'chart-image-mail-v1' && $lane['runtime'] === 'php'
                && $lane['builder'] === 'reference' && ($lane['model'] ?? null) === null
                && ($lane['reference'] ?? null) === 'chart-image-mail-v1' ? ['fancy-cms', 'fine-print'] : [];
        }
        if ($kind === 'hash-chain') {
            return ($test['slug'] ?? null) === 'hash-chain-storage-v1' && $lane['runtime'] === 'php'
                && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'hash-chain-v1'
                ? ['fancy-hash-chain'] : [];
        }
        if ($kind === 'agent-flo') {
            // This host selects and proves only agent-flo. Its scripted provider
            // dependencies are version records, not independently selected candidates.
            return ['agent-flo'];
        }
        if (in_array($kind, ['site', 'copilot'], true)) {
            $manifest = KitManifest::read();
            $roots = ['fancy-starter-kit', ...$this->repos('npm', $manifest['npm']), ...$this->repos('packagist', $manifest['composer'])];
            if ($model) {
                $roots = [...$roots, 'charlotte', 'prism-harness'];
            }

            return $this->closure($roots);
        }
        if ($kind === 'laravel-host') {
            $repo = LaravelHostPackages::forSlug($test['slug']) ?? LaravelHostPackages::forReference($lane['reference'] ?? null);
            if ($repo === null) {
                throw new RuntimeException('No Laravel package is mapped to this brief/reference.');
            }

            return $this->closure([$repo]);
        }
        $roots = BenchmarkCandidates::declaredFor($test, [$lane]);
        if ($kind === 'agent-chat') {
            $roots = [...$roots, 'prism-harness', ...$this->repos('packagist', array_keys(AgentChatHost::REQUIRE))];
        }
        if ($kind === 'cowork') {
            $roots[] = SocketServer::REPO;
        }
        // The originals run too, at a release or at their own candidate.
        if ($kind === 'language-twins') {
            $roots = TwinPackages::repos(TwinBriefs::find((string) $test['slug'])['family']);
        }
        // TemplateHost installs its document writer even when the optional candidate is absent.
        if ($kind === 'template') {
            $roots[] = 'fine-print';
        }

        return $this->closure($roots);
    }

    private function repos(string $ecosystem, array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $repo = $this->names[$ecosystem.':'.$name] ?? null;
            if ($repo === null) {
                throw new RuntimeException('Missing package-loading metadata for '.$ecosystem.':'.$name.'.');
            }
            $out[] = $repo;
        }

        return $out;
    }

    private function closure(array $roots): array
    {
        $seen = [];
        while ($roots !== []) {
            $repo = array_pop($roots);
            if (isset($seen[$repo])) {
                continue;
            }
            if (! isset($this->graph[$repo])) {
                throw new RuntimeException('Missing runtime dependency contract for '.$repo.'.');
            }
            $seen[$repo] = true;
            $roots = [...$roots, ...$this->graph[$repo]['dependencies']];
        }

        return array_keys($seen);
    }
}
