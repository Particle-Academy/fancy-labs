<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;

/** Raw source identities and independent launcher expectations, frozen before pip. */
final class PythonCandidateGit
{
    /** Metadata only: isolated stdlib, explicit site path, no site initialisation. */
    public static function readbackCommand(string $python, string $environment, string $name): array
    {
        $script = <<<'PY'
import json,re,sys
from pathlib import Path
from importlib.metadata import distributions
root=Path(sys.argv[1]).resolve(strict=True)
sites=[p for p in [root/'Lib/site-packages',*root.glob('lib/python*/site-packages')] if p.is_dir()]
if len(sites)!=1: raise RuntimeError('Cannot identify the Python metadata directory')
normal=lambda s: re.sub(r'[-_.]+','-',s).lower()
matches=[d for d in distributions(path=[str(sites[0])]) if normal(d.metadata.get('Name',''))==normal(sys.argv[2])]
if len(matches)!=1: raise RuntimeError('Cannot identify one installed Python distribution')
dist=matches[0]
direct=json.loads((Path(dist._path)/'direct_url.json').read_text(encoding='utf-8'))
print(json.dumps({'commit':direct.get('vcs_info',{}).get('commit_id'),'version':dist.version}))
PY;

        return [$python, '-I', '-S', '-B', '-c', $script, $environment, $name];
    }

    public static function environment(string $root): array
    {
        return array_replace(CertificateGit::environmentFor($root), [
            'GIT_CONFIG_COUNT' => '3',
            'GIT_CONFIG_KEY_0' => 'core.autocrlf', 'GIT_CONFIG_VALUE_0' => 'false',
            'GIT_CONFIG_KEY_1' => 'core.eol', 'GIT_CONFIG_VALUE_1' => 'lf',
            'GIT_CONFIG_KEY_2' => 'core.attributesFile', 'GIT_CONFIG_VALUE_2' => '',
            'GIT_ATTR_NOSYSTEM' => '1', 'SOURCE_DATE_EPOCH' => '315532800',
        ]);
    }

    public static function prepare(string $root, string $python, string $environment, string $repo, string $name, string $commit, callable $run, ?CandidateOrigin $origin = null): array
    {
        if (file_exists($root) || is_link($root)) {
            throw new RuntimeException('Python source verification needs a fresh private directory; existing evidence was preserved.');
        }
        $parent = realpath(dirname($root));
        if ($parent === false || SafePaths::norm($parent) !== SafePaths::norm(dirname($root))) {
            throw new RuntimeException('Python source verification needs a canonical private parent.');
        }
        File::ensureDirectoryExists($root);
        if (SafePaths::isLink($root) || SafePaths::norm((string) realpath($root)) !== SafePaths::norm($root)) {
            throw new RuntimeException('Python source verification escaped its private directory.');
        }
        $source = $root.'/source.git';
        try {
            $output = $run([$python, '-I', '-S', '-B', base_path('lanes/python/verify_candidate_source.py'),
                'prepare', $environment, $repo, $name, $commit, $source, $root.'/expected-launchers', ($origin ?? CandidateOrigin::make($repo))->pipUrl()], self::environment($root));
            $plan = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($plan) || ($plan['schema'] ?? null) !== 'flabs.python-source-plan.v2'
                || ($plan['repo'] ?? null) !== $repo || ($plan['name'] ?? null) !== $name || ($plan['commit'] ?? null) !== $commit
                || ! is_array($plan['tree'] ?? null) || $plan['tree'] === [] || ! is_array($plan['launchers'] ?? null)
                || ($plan['source_date_epoch'] ?? null) !== '315532800') {
                throw new RuntimeException('Python source preparation did not prove the selected raw Git tree.');
            }
            $path = $root.'/source-plan.json';
            File::put($path, $output);
            if (File::get($path) !== $output) {
                throw new RuntimeException('Cannot freeze the independent Python source plan.');
            }

            return ['path' => $path, 'sha256' => hash('sha256', $output)];
        } finally {
            // The child can die before its finally. This clone did not exist
            // before this call; never remove an existing checkout or cache.
            if (file_exists($source) || is_link($source)) {
                $removed = (new SafePaths($root))->delete($source);
                if (! $removed['ok']) {
                    throw new RuntimeException('Could not remove the private Python source proof clone.');
                }
            }
        }
    }

    public static function verify(array $plan, string $python, string $environment, string $repo, string $name, string $commit, callable $run, ?CandidateOrigin $origin = null): array
    {
        $path = $plan['path'] ?? null;
        if (! is_string($path) || ! is_string($plan['sha256'] ?? null) || ! is_file($path) || SafePaths::isLink($path)
            || ! hash_equals($plan['sha256'], (string) hash_file('sha256', $path))) {
            throw new RuntimeException('The frozen Python source plan changed during installation.');
        }
        $output = $run([$python, '-I', '-S', '-B', base_path('lanes/python/verify_candidate_source.py'),
            'verify', $environment, $repo, $name, $commit, $path, $plan['sha256'], ($origin ?? CandidateOrigin::make($repo))->pipUrl()], self::environment(dirname($path)));
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($report) || ($report['schema'] ?? null) !== 'flabs.python-source.v2'
            || ($report['repo'] ?? null) !== $repo || ($report['name'] ?? null) !== $name || ($report['commit'] ?? null) !== $commit
            || ! is_array($report['files'] ?? null) || $report['files'] === [] || ! is_array($report['launchers'] ?? null)
            || ! is_int($report['bytecode_files'] ?? null) || $report['bytecode_files'] < 0) {
            throw new RuntimeException('Python source verification did not prove the selected installed files.');
        }
        $result = dirname($path).'/source-verification.json';
        File::put($result, $output);
        if (File::get($result) !== $output) {
            throw new RuntimeException('Cannot retain the verified Python source receipt.');
        }

        return ['path' => $result, 'sha256' => hash('sha256', $output), 'plan' => $plan];
    }
}
