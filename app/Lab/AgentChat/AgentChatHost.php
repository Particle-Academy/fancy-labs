<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\StarterArchive;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The `agent-chat` benchmark's Laravel host: the starter kit, at the same
 * commit the golden kit host is built from (what `laravel new --using` gives a
 * consumer), with the fancy-chat-php candidate required from its source tree,
 * and particle-academy/prism-graph from Packagist for the optional KnowledgeBridge
 * (fancy-chat-php suggests it, >=0.4 for `getSource`). Prism Harness and Prism come
 * with fancy-chat-php, from Packagist, as they would for a consumer.
 *
 * It is the SidecarHost shape, kept as its own class so the sidecar, passkeys and
 * cowork hosts' keys never move. Until fancy-chat-php 0.2.0 it had two candidates
 * (fancy-chat-prism-php too); a stale record of that one is ignored.
 *
 * The fancy-chat-php path repository is given the version `dev-main` and the root
 * require aliases it to the release version its tree names (`dev-main as 0.2.0`,
 * requireConstraint): the candidate tree is what satisfies any constraint on it,
 * and nothing is fetched from git behind the lab's back.
 *
 * `lab-candidates.json` names the tree in the shape UsedPackages credits (a
 * path dist only when it is exactly that tree, to the repo the record names).
 * Built once per key (format, starter commit, candidates) and read-only after.
 */
class AgentChatHost
{
    /** 3: one PHP candidate (fancy-chat-php 0.2.0), prism-graph ^0.4. */
    private const FORMAT = 3;

    /** The version each path repository stands in as (see the class comment). */
    public const VERSIONS = ['fancy-chat-php' => 'dev-main'];

    /**
     * The root require for one candidate: its path repository's dev version, aliased
     * to the release version its tree's CHANGELOG names when it has one
     * (`dev-main as 0.2.0`), so a constraint on either resolves against the same
     * tree and nothing is fetched from git or Packagist.
     *
     * @param  array<string,mixed>  $candidate
     */
    public static function requireConstraint(string $repo, array $candidate): string
    {
        $dev = self::VERSIONS[$repo];
        $version = $candidate['version'] ?? null;

        return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? "{$dev} as {$version}" : $dev;
    }

    /** Required from Packagist beside the candidates. */
    public const REQUIRE = ['particle-academy/prism-graph' => '^0.4'];

    public const MARKER = '.agent-chat-host.json';

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.agent_chat.root'), '/\\');
    }

    /** @return array<string, array<string,mixed>> the installed host-path candidates, by repo */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach (AgentChatPackages::hostRepos() as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'host-path' && is_string($c['path'] ?? null)) {
                $out[$repo] = $c;
            }
        }
        if (($graph = AgentChatGraphCandidate::selected()) !== null) {
            $out[AgentChatGraphCandidate::REPO] = $graph;
        }

        return $out;
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $out = [];
        foreach ($this->candidates() as $repo => $c) {
            $out[$repo] = ['name' => (string) $c['name'], 'kind' => 'composer', 'commit' => strtolower((string) $c['commit']), 'path' => (string) $c['path']];
            if ($repo === AgentChatGraphCandidate::REPO) {
                $out[$repo]['tree_sha256'] = $c['tree_sha256'];
                $out[$repo]['version'] = $c['version'];
            }
        }

        return $out;
    }

    public function key(): string
    {
        return substr(hash('sha256', (string) json_encode([
            'format' => self::FORMAT,
            'starter' => (new KitSiteHost)->starter()['commit'],
            'candidates' => $this->labCandidatesRecord(),
            'require' => self::REQUIRE,
        ])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/hosts/'.$this->key();
    }

    /**
     * The built host, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        foreach (AgentChatPackages::hostRepos() as $repo) {
            if (! isset($this->candidates()[$repo])) {
                throw new RuntimeException("No {$repo} candidate is installed: run `php artisan lab:install-candidate {$repo} <sha>`.");
            }
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the agent-chat host build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
            if (is_array($info)) {
                if (($graph = AgentChatGraphCandidate::selected()) !== null) {
                    try {
                        AgentChatGraphProvenance::host($dir, $info, $graph);
                    } catch (Throwable $error) {
                        throw new RuntimeException('Cached graph host '.$dir.' refused: '.$error->getMessage().' Remove this host folder and run again; evidence was left intact.', previous: $error);
                    }
                }
                LabGc::touch($dir);

                return $info + ['dir' => $dir, 'built_now' => false];
            }

            return $this->build($dir, $say) + ['dir' => $dir, 'built_now' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> */
    private function build(string $dir, callable $say): array
    {
        $starter = (new KitSiteHost)->starter();
        $graph = AgentChatGraphCandidate::selected();
        $records = $this->labCandidatesRecord();
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp.'/database');
        File::put($tmp.'/database/build.sqlite', '');
        $env = KitProcessEnv::make($tmp.'/database/build.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $php = (string) config('lab.kit_site.php');
        $timings = [];

        $step = function (string $name, array $command, array $environment = []) use (&$timings, $tmp, $env, $say): void {
            $say("agent-chat host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, array_replace($env, $environment), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $step('starter archive', StarterArchive::command($starter['repo'], $starter['commit'], $tmp.'/starter.tar'), StarterArchive::environment($starter['repo']));
        $step('starter extract', ['tar', '-xf', 'starter.tar']);
        File::delete($tmp.'/starter.tar');
        $step('composer install', [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist']);

        $require = [];
        foreach ($records as $repo => $record) {
            if ($repo === AgentChatGraphCandidate::REPO) {
                continue;
            }
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
                'options' => ['symlink' => false, 'versions' => [$record['name'] => self::VERSIONS[$repo]]]], JSON_UNESCAPED_SLASHES);
            $step("candidate repository {$repo}", [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository]);
            $require[] = $record['name'].':'.self::requireConstraint($repo, $this->candidates()[$repo] ?? []);
        }
        foreach (self::REQUIRE as $name => $constraint) {
            $require[] = $name.':'.$constraint;
        }
        $step('candidate require', [$composer, 'require', '--no-interaction', '--no-progress', '--with-all-dependencies', ...$require]);
        $graphInfo = [];
        if ($graph !== null) {
            $before = json_decode(File::get($tmp.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
            File::copy($tmp.'/composer.lock', $tmp.'/graph-base.lock');
            $step('graph candidate repository', [$composer, 'config', 'repositories.lab-prism-graph',
                json_encode(AgentChatGraphCandidate::repository($graph), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
            $step('graph candidate resolve', [$composer, 'update', AgentChatGraphCandidate::NAME, '--minimal-changes',
                '--no-install', '--no-interaction', '--no-progress', '--no-scripts', '--no-plugins']);
            $difference = AgentChatGraphCandidate::lockDifference($before, json_decode(File::get($tmp.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR));
            File::put($tmp.'/graph-lock-difference.json', json_encode($difference, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $step('graph candidate install', [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist', '--no-scripts', '--no-plugins']);
            AgentChatGraphCandidate::assertCurrent($graph);
            AgentChatGraphProvenance::installed($tmp, $graph);
            AgentChatGraphCandidate::rediscover($tmp, $graph, $step);
            $hashes = [];
            foreach (['composer.json', 'composer.lock', 'graph-base.lock', 'graph-lock-difference.json', 'bootstrap/cache/packages.php'] as $file) {
                $hashes[$file] = hash_file('sha256', $tmp.'/'.$file);
            }
            $graphInfo = ['graph_candidate' => $graph, 'graph_lock_difference' => $difference,
                'graph_host_sha256' => $hashes];
        }
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::copy($tmp.'/.env.example', $tmp.'/.env');
        $step('key', [$php, 'artisan', 'key:generate', '--force', '--no-interaction']);

        $info = $graphInfo + [
            'key' => basename($dir),
            'starter_commit' => $starter['commit'],
            'starter_version' => $starter['version'],
            'candidates' => array_map(static fn (array $r): array => ['name' => $r['name'], 'commit' => $r['commit']], $records),
            'require' => self::REQUIRE,
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the agent-chat host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/*', GLOB_ONLYDIR) ?: [] as $old) {
            $oldInfo = is_file($old.'/'.self::MARKER) ? json_decode((string) file_get_contents($old.'/'.self::MARKER), true) : null;
            if ($graph === null && ! isset($oldInfo['graph_candidate']) && $old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
