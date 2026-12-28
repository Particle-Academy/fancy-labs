<?php

declare(strict_types=1);

namespace App\Lab\Template;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `template` benchmark's host: a bare Composer project with the
 * fancy-template candidate required from a path repository, together with the
 * fine-print candidate when installed, else its Packagist release. No
 * framework: fancy-template has none, and the driver (lanes/template/quote.php)
 * loads only the host's own autoloader.
 *
 * Keyed on the candidate's commit and the fine-print constraint; built once
 * under a lock into a `.building` directory moved into place only when complete.
 */
class TemplateHost
{
    private const FORMAT = 1;

    /** The branch the candidate stands in for, aliased to its release version. */
    public const VERSION = 'dev-main';

    /** The writer release used only when no fine-print candidate is installed. */
    public const FINE_PRINT = 'particle-academy/fine-print:^0.8';

    public const MARKER = '.template-host.json';

    /** @param array<string,mixed> $candidate */
    public static function requireConstraint(array $candidate): string
    {
        $version = $candidate['version'] ?? null;

        return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? self::VERSION." as {$version}" : self::VERSION;
    }

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.template.root'), '/\\');
    }

    /** @return array<string, array<string,mixed>> */
    public function candidates(): array
    {
        $state = (new CandidateInstaller)->state();
        $out = [];
        foreach ([...TemplatePackages::hostRepos(), 'fine-print'] as $repo) {
            $c = $state[$repo] ?? null;
            if ($repo === 'fine-print' && $c !== null && (! is_array($c) || ($c['kind'] ?? null) !== 'host-path'
                || ($c['name'] ?? null) !== 'particle-academy/fine-print' || ! is_string($c['path'] ?? null)
                || preg_match('/^[0-9a-f]{40}$/i', (string) ($c['commit'] ?? '')) !== 1)) {
                throw new RuntimeException('The fine-print candidate is not a recorded host-path tree; release fallback refused.');
            }
            if (is_array($c) && ($c['kind'] ?? null) === 'host-path' && is_string($c['path'] ?? null)) {
                $out[$repo] = $c;
            }
        }
        if (($expression = ExpressionCandidate::selected()) !== null) {
            $out[ExpressionCandidate::REPO] = $expression;
        }

        return $out;
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $out = [];
        foreach ($this->candidates() as $repo => $c) {
            $out[$repo] = ['name' => (string) $c['name'], 'kind' => 'composer', 'commit' => strtolower((string) $c['commit']), 'path' => (string) $c['path']];
        }

        return $out;
    }

    public function key(): string
    {
        return substr(hash('sha256', (string) json_encode([
            'format' => self::FORMAT,
            'fine_print' => self::FINE_PRINT,
            'candidates' => $this->labCandidatesRecord(),
        ])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/hosts/'.$this->key();
    }

    /** @return array<string,mixed> the host record plus `dir` and `built_now` */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        foreach (TemplatePackages::hostRepos() as $repo) {
            if (! isset($this->candidates()[$repo])) {
                throw new RuntimeException("No {$repo} candidate is installed: run `php artisan lab:install-candidate {$repo} <sha>`.");
            }
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the template host build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
            if (is_array($info)) {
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
        $records = $this->labCandidatesRecord();
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        $env = KitProcessEnv::make($tmp.'/unused.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $timings = [];

        $step = function (string $name, array $command) use (&$timings, $tmp, $env, $say): void {
            $say("template host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, $env, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        File::put($tmp.'/composer.json', json_encode([
            'name' => 'flabs/template-host',
            'description' => 'The template benchmark host: a consumer of fancy-template and fine-print.',
            'type' => 'project',
            'require' => new \stdClass,
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $require = [];
        foreach ($records as $repo => $record) {
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
                'options' => ['symlink' => false, 'versions' => [$record['name'] => self::VERSION]]], JSON_UNESCAPED_SLASHES);
            $step("candidate repository {$repo}", [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository]);
            $require[] = $record['name'].':'.self::requireConstraint($this->candidates()[$repo] ?? []);
        }
        if (! isset($records['fine-print'])) {
            $require[] = self::FINE_PRINT;
        }
        $step('require', [$composer, 'require', '--no-interaction', '--no-progress', '--with-all-dependencies', ...$require]);
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $info = [
            'key' => basename($dir),
            'fine_print' => isset($records['fine-print']) ? $records['fine-print']['name'].':'.self::requireConstraint($this->candidates()['fine-print']) : self::FINE_PRINT,
            'candidates' => array_map(static fn (array $r): array => ['name' => $r['name'], 'commit' => $r['commit']], $records),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the template host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
