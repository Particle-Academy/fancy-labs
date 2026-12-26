<?php

declare(strict_types=1);

namespace App\Lab\Records;

use App\Lab\AgentChat\AgentChatFixture;
use App\Lab\AgentChat\AgentChatHost;
use App\Lab\AgentFlo\AgentFloHost;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ConnectorForward\ConnectorForwardFixture;
use App\Lab\ConnectorForward\ConnectorForwardHost;
use App\Lab\Cowork\CoworkFixture;
use App\Lab\FunLab\FunLabFixture;
use App\Lab\FunLab\FunLabHost;
use App\Lab\Gc\SafePaths;
use App\Lab\GitAdapter\GitAdapterFixture;
use App\Lab\GitAdapter\GitAdapterHost;
use App\Lab\Graph\GraphFixture;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\LanguageTwins\TwinHost;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\Map\MapFixture;
use App\Lab\Passkeys\PasskeysFixture;
use App\Lab\Pixel\PixelFixture;
use App\Lab\Pixel\PixelHost;
use App\Lab\Screens\ScreensPackages;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Sign\SignFixture;
use App\Lab\Sign\SignHost;
use App\Lab\Template\TemplateHost;
use App\Lab\Terminal\TerminalPackages;

/**
 * What `lab:kit-host` and `lab:install-candidate` leave behind, for
 * /records/kit-host. Read-only, and it spawns nothing.
 *
 * `lab:kit-host --status` derives the CURRENT key with git (the starter's
 * lockfiles), which a page load must not do. So this lists every golden host on
 * disk with what it recorded about itself, and a `.building` directory as a
 * build that did not finish; the newest built one is what the next lane serves
 * unless the key has moved, and the page says exactly that.
 */
final class KitHostRecord
{
    /** @return array<string,mixed> */
    public function present(): array
    {
        $host = new KitSiteHost;
        $root = $host->root();
        $goldens = [];

        foreach (glob($root.'/golden/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $building = str_ends_with($name, '.building');
            $info = is_file($dir.'/.kit-host.json') ? json_decode((string) file_get_contents($dir.'/.kit-host.json'), true) : null;
            $key = $building ? substr($name, 0, -strlen('.building')) : $name;
            $goldens[] = [
                'key' => $key,
                'building' => $building,
                'built_at' => is_array($info) ? ($info['built_at'] ?? null) : null,
                'starter_commit' => is_array($info) ? ($info['starter_commit'] ?? null) : null,
                'starter_version' => is_array($info) ? ($info['starter_version'] ?? null) : null,
                'starter_source' => is_array($info) ? ($info['starter_source'] ?? null) : null,
                'timings_s' => is_array($info) ? ($info['timings_s'] ?? []) : [],
                'candidates' => is_array($info) ? ($info['candidates'] ?? []) : [],
                'npm' => is_array($info) ? ($info['npm'] ?? []) : [],
                'composer' => is_array($info) ? ($info['composer'] ?? []) : [],
                'overlay' => is_array($info) ? ($info['overlay'] ?? []) : [],
                'has_build_log' => is_file($dir.'/build.log'),
                'build_log_url' => is_file($dir.'/build.log') ? '/records/kit-host/'.rawurlencode($name).'/build-log' : null,
                'modified_at' => gmdate('Y-m-d\TH:i:s\Z', (int) filemtime($dir)),
            ];
        }
        usort($goldens, static fn (array $a, array $b): int => $b['modified_at'] <=> $a['modified_at']);

        $lanes = [];
        foreach (app(CandidateInstaller::class)->state() as $repo => $entry) {
            $lanes[] = ['package' => (string) $repo, 'ecosystem' => $entry['ecosystem'] ?? null, 'commit' => $entry['commit'] ?? null,
                'restores_to' => FixtureCandidateHistory::restoreLabel($entry), 'name' => $entry['name'] ?? null,
                'kind' => $entry['kind'] ?? null, 'integrity' => $entry['integrity'] ?? null];
        }

        // The fixture hosts: the sidecar-auth benchmark's Laravel hosts
        // (App\Lab\Sidecar\SidecarHost), the passkeys benchmark's Laravel host
        // (SidecarHost::forPasskeys) and its Node fixture project
        // (App\Lab\Passkeys\PasskeysFixture), each with its build log.
        $sidecarHosts = [];
        $sources = [
            ['sidecar-auth', 'Laravel host', (new SidecarHost)->root().'/hosts/*', '.sidecar-host.json'],
            ['passkeys', 'Laravel host', SidecarHost::forPasskeys()->root().'/hosts/*', '.sidecar-host.json'],
            ['passkeys', 'Node fixture (browser app + Node host)', (new PasskeysFixture)->root().'/fixture/*', '.fixture.json'],
            ['cowork', 'Laravel host (with Reverb)', SidecarHost::forCowork()->root().'/hosts/*', '.sidecar-host.json'],
            ['cowork', 'Browser fixture (two-peer app)', (new CoworkFixture)->root().'/fixture/*', '.fixture.json'],
            ['agent-chat', 'Laravel host (fancy-chat-php on Prism Harness)', (new AgentChatHost)->root().'/hosts/*', AgentChatHost::MARKER],
            ['agent-chat', 'Browser fixture (fancy-chat-ui + fancy-chat-js)', (new AgentChatFixture)->root().'/fixture/*', '.fixture.json'],
            ['fun-lab', 'Laravel host (laravel-fun-lab)', (new FunLabHost)->root().'/hosts/*', FunLabHost::MARKER],
            ['sign', 'Laravel host (fancy-sign + fine-print)', (new SignHost)->root().'/hosts/*', SignHost::MARKER],
            ['sign', 'Browser fixture (fancy-sign-ui)', (new SignFixture)->root().'/fixture/*', '.fixture.json'],
            ['fun-lab', 'Node fixture (fancy-fun-lab-js)', (new FunLabFixture)->root().'/fixture/*', FunLabFixture::MARKER],
            ['template', 'Composer host (fancy-template + fine-print)', (new TemplateHost)->root().'/hosts/*', TemplateHost::MARKER],
            ['pixel', 'Composer host (fancy-heuristics)', (new PixelHost)->root().'/hosts/*', PixelHost::MARKER],
            ['pixel', 'Fixture (fancy-pixel)', (new PixelFixture)->root().'/fixture/*', '.fixture.json'],
            ['terminal', 'Isolated Node terminal consumer', TerminalPackages::config()['root'].'/fixtures/*', '.terminal-fixture.json'],
            ['graph', 'Browser fixture (fancy-graph + fancy-3d-three)', (new GraphFixture)->root().'/fixture/*', '.fixture.json'],
            ['map', 'Browser fixture (fancy-map with Leaflet)', (new MapFixture)->root().'/fixture/*', '.fixture.json'],
            ['screens', 'Browser fixture (fancy-screens consumer)', ScreensPackages::fixtures(), '.fixture.json'],
            ['http-guard', 'Laravel host (fancy-http-guard)', SidecarHost::forHttpGuard()->root().'/hosts/*', '.sidecar-host.json'],
            ['connector-forward', 'Composer Inbox host (fancy-connector-core)', (string) config('lab.connector_forward.root').'/hosts/*', ConnectorForwardHost::MARKER],
            ['agent-flo', 'Independent agent-flo consumer', (string) config('lab.agent_flo.root').'/hosts/*', AgentFloHost::MARKER],
            ['connector-forward', 'Node Inbox fixture (fancy-connector-core, packed)', (string) config('lab.connector_forward.root').'/fixture/*', ConnectorForwardFixture::MARKER],
            ['laravel-jobs', 'Laravel host (laravel-jobs + the host overlay)', SidecarHost::forLaravelJobs()->root().'/hosts/*', '.sidecar-host.json'],
            ...array_map(static fn (string $repo): array => ['laravel-host', "Laravel host ({$repo} + the host overlay)", SidecarHost::forLaravelHost($repo)->root().'/hosts/*', '.sidecar-host.json'],
                array_keys(LaravelHostPackages::all())),
            ['git-adapter', 'Composer host (a fancy-git PHP adapter)', (string) config('lab.git_adapter.root').'/hosts/*', GitAdapterHost::MARKER],
            ['git-adapter', 'Node fixture (a fancy-git TypeScript adapter)', (string) config('lab.git_adapter.root').'/fixture/*', GitAdapterFixture::MARKER],
            ['language-twins', 'Composer project (one family\'s PHP package)', TwinHost::base().'/*/hosts/*', TwinHost::MARKER],
            ['language-twins', 'Node project (one family\'s npm package)', TwinHost::base().'/*/fixture/*', TwinHost::MARKER],
        ];
        foreach ($sources as [$benchmark, $what, $pattern, $marker]) {
            foreach (is_array($pattern) ? $pattern : (glob($pattern, GLOB_ONLYDIR) ?: []) as $dir) {
                $name = basename($dir);
                $info = is_file($dir.'/'.$marker) ? json_decode((string) file_get_contents($dir.'/'.$marker), true) : null;
                $candidate = is_array($info) ? ($info['candidate'] ?? null) : null;
                if (is_array($info) && is_array($info['candidates'] ?? null)) {
                    // A fixture packs several: listed by name and commit.
                    $candidate = ['name' => implode(', ', array_column($info['candidates'], 'name')), 'commit' => implode(', ', array_column($info['candidates'], 'commit'))];
                }
                $sidecarHosts[] = [
                    'benchmark' => $benchmark,
                    'what' => $what,
                    'key' => str_ends_with($name, '.building') ? substr($name, 0, -strlen('.building')) : $name,
                    // A fixture with no record is a build that did not finish.
                    'building' => str_ends_with($name, '.building') || ! is_array($info),
                    'built_at' => is_array($info) ? ($info['built_at'] ?? null) : null,
                    'starter_commit' => is_array($info) ? ($info['starter_commit'] ?? null) : null,
                    'candidate' => $candidate,
                    'timings_s' => is_array($info) ? ($info['timings_s'] ?? []) : [],
                    'build_log_url' => ($benchmark === 'screens' ? $this->screensLog($dir, false) !== null : is_file($dir.'/build.log')) ? '/records/kit-host/'.rawurlencode($name).'/build-log' : null,
                    'adapter_build_log_url' => $benchmark === 'screens' && $this->screensLog($dir, true) !== null ? '/records/kit-host/'.rawurlencode($name).'/adapter-build-log' : null,
                ];
            }
        }

        $site = [];
        foreach ($host->candidates() as $repo => $c) {
            $site[] = ['package' => (string) $repo, 'name' => $c['name'] ?? null, 'commit' => $c['commit'] ?? null,
                'kind' => $c['kind'] ?? 'npm', 'integrity' => $c['integrity'] ?? null, 'source' => $c['source'] ?? null];
        }

        return ['root' => $root, 'goldens' => $goldens, 'lane_candidates' => $lanes, 'site_candidates' => $site, 'sidecar_hosts' => $sidecarHosts];
    }

    /** A golden's (or a sidecar host's) build.log, by directory name exactly as listed, or null. */
    public function buildLog(string $name): ?string
    {
        $dirs = [...(glob((new KitSiteHost)->root().'/golden/*', GLOB_ONLYDIR) ?: []), ...(glob((new SidecarHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []),
            ...(glob(SidecarHost::forPasskeys()->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new PasskeysFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob(SidecarHost::forCowork()->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new CoworkFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new AgentChatHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new AgentChatFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new FunLabHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new FunLabFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new SignHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new SignFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new TemplateHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new PixelHost)->root().'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((new PixelFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob(TerminalPackages::config()['root'].'/fixtures/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new GraphFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((new MapFixture)->root().'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...ScreensPackages::fixtures(),
            ...(glob(SidecarHost::forHttpGuard()->root().'/hosts/*', GLOB_ONLYDIR) ?: []),
            ...(glob(SidecarHost::forLaravelJobs()->root().'/hosts/*', GLOB_ONLYDIR) ?: []),
            ...array_merge(...array_map(static fn (string $repo): array => glob(SidecarHost::forLaravelHost($repo)->root().'/hosts/*', GLOB_ONLYDIR) ?: [],
                array_keys(LaravelHostPackages::all()))),
            ...(glob((string) config('lab.connector_forward.root').'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((string) config('lab.connector_forward.root').'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob((string) config('lab.git_adapter.root').'/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob((string) config('lab.git_adapter.root').'/fixture/*', GLOB_ONLYDIR) ?: []),
            ...(glob(TwinHost::base().'/*/hosts/*', GLOB_ONLYDIR) ?: []), ...(glob(TwinHost::base().'/*/fixture/*', GLOB_ONLYDIR) ?: [])];
        foreach ($dirs as $dir) {
            if (basename($dir) === $name && is_file($dir.'/build.log')) {
                if (in_array($dir, ScreensPackages::fixtures(), true)) {
                    return $this->screensLog($dir, false);
                }

                return $dir.'/build.log';
            }
        }

        return null;
    }

    public function adapterBuildLog(string $name): ?string
    {
        foreach (ScreensPackages::fixtures() as $dir) {
            if (basename($dir) === $name) {
                return $this->screensLog($dir, true);
            }
        }

        return null;
    }

    private function screensLog(string $dir, bool $adapter): ?string
    {
        $root = ScreensPackages::availableRoot();
        $parent = $adapter ? $dir.'/adapter' : $dir;
        $file = $parent.'/build.log';
        if ($root === null || SafePaths::isLink($parent) || ! is_file($file)) {
            return null;
        }

        return (new SafePaths($root))->contained($file);
    }
}
