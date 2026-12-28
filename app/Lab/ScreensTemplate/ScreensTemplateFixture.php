<?php

declare(strict_types=1);

namespace App\Lab\ScreensTemplate;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Template\ExpressionCandidate;
use App\Lab\Template\TemplateHost;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ScreensTemplateFixture
{
    public static function selected(): array
    {
        $entry = app(CandidateInstaller::class)->state()['fancy-template'] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path' || ($entry['ecosystem'] ?? null) !== 'packagist'
            || ($entry['name'] ?? null) !== 'particle-academy/fancy-template'
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('Install an exact fancy-template candidate before running the saved-screen reference.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory((string) config('lab.template.root')))->snapshot($entry)) {
            throw new RuntimeException('The selected fancy-template candidate changed; build refused.');
        }
        foreach (['composer.json', 'package.json', 'php/src/Template.php', 'src/index.ts'] as $file) {
            if (! is_file($entry['path'].'/'.$file)) {
                throw new RuntimeException('The selected template candidate is missing '.$file);
            }
        }

        return $entry;
    }

    public static function hashes(string $directory): array
    {
        $files = [];
        foreach (File::allFiles($directory, true) as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('A linked runtime module is not verifiable.');
            }
            $files[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public static function verify(array $fixture): void
    {
        if (($fixture['candidate'] ?? null) !== self::selected()) {
            throw new RuntimeException('The saved-screen candidate selection changed.');
        }
        $expression = $fixture['expression'] ?? null;
        ExpressionCandidate::verifySelection($expression);
        if ($expression !== null) {
            // Installation identity only. This metadata check earns no usage;
            // the approved saved document never calls the expression evaluator.
            $used = UsedPackages::projectUsage($fixture['dir'].'/php', [ExpressionCandidate::COMPOSER])['used'];
            ExpressionCandidate::verifyPhp($fixture['dir'].'/php', $used, $expression);
            ExpressionCandidate::verifyNpm($fixture['dir'].'/source', $expression);
        }
        $dir = $fixture['dir'];
        foreach (['php/vendor/particle-academy/fancy-template/php/src', 'source/src', 'source/dist', 'browser/dist'] as $module) {
            if (self::hashes($dir.'/'.$module) !== ($fixture['modules'][$module] ?? null)) {
                throw new RuntimeException('The saved-screen installed runtime bytes changed: '.$module);
            }
        }
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        $expression = ExpressionCandidate::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing saved-screen evidence is preserved.');
        }
        File::ensureDirectoryExists($directory.'/php');
        File::copyDirectory($candidate['path'], $directory.'/source');
        $source = str_replace('\\', '/', $directory.'/source');
        $manifest = self::composerManifest($candidate, $source, $expression);
        File::put($directory.'/php/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->command([(string) config('lab.kit_site.composer'), 'install', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist'], $directory.'/php', $directory);
        if ($expression !== null) {
            File::put($directory.'/php/lab-candidates.json', json_encode([ExpressionCandidate::REPO => ExpressionCandidate::composerRecord($expression)], JSON_THROW_ON_ERROR));
        }
        if (self::hashes($directory.'/php/vendor/particle-academy/fancy-template/php/src') !== self::hashes($candidate['path'].'/php/src')) {
            throw new RuntimeException('Composer did not install the selected template bytes.');
        }
        $npm = (string) config('lab.kit_site.npm');
        $node = (string) config('lab.lanes.node');
        $this->command([$npm, 'ci', '--ignore-scripts', '--no-audit', '--no-fund'], $directory.'/source', $directory);
        if ($expression !== null) {
            // Only this disposable build copy changes. The retained template,
            // its repository and its declared dependencies stay untouched.
            $this->command([$npm, 'install', '--ignore-scripts', '--no-audit', '--no-fund', '--save-exact',
                'file:'.str_replace('\\', '/', $expression['npm']['tarball'])], $directory.'/source', $directory);
            ExpressionCandidate::verifyNpm($directory.'/source', $expression);
        }
        $this->command([$node, 'node_modules/tsup/dist/cli-default.js', 'src/index.ts', '--format', 'esm,cjs', '--dts', '--clean'], $directory.'/source', $directory);
        if (self::hashes($directory.'/source/src') !== self::hashes($candidate['path'].'/src')) {
            throw new RuntimeException('The template build changed the selected source.');
        }
        File::ensureDirectoryExists($directory.'/browser');
        File::copyDirectory(base_path('lanes/screens-template/host'), $directory.'/browser');
        $spec = json_decode(File::get(base_path('lanes/screens-template/saved.json')), true, flags: JSON_THROW_ON_ERROR);
        File::put($directory.'/browser/package.json', json_encode(['name' => 'flabs-saved-screen-browser', 'private' => true, 'type' => 'module', 'dependencies' => $spec['peers']], JSON_THROW_ON_ERROR));
        $this->command([$npm, 'install', '--ignore-scripts', '--no-audit', '--no-fund'], $directory.'/browser', $directory);
        $this->command([$node, base_path('node_modules/vite/bin/vite.js'), 'build'], $directory.'/browser', $directory);
        $modules = [];
        foreach (['php/vendor/particle-academy/fancy-template/php/src', 'source/src', 'source/dist', 'browser/dist'] as $module) {
            $modules[$module] = self::hashes($directory.'/'.$module);
        }
        $fixture = ['dir' => $directory, 'candidate' => $candidate, 'expression' => $expression, 'modules' => $modules];
        File::put($directory.'/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::verify($fixture);

        return $fixture;
    }

    public static function composerManifest(array $candidate, string $source, ?array $expression): array
    {
        $manifest = ['name' => 'flabs/screens-template-consumer', 'require' => ['particle-academy/fancy-template' => TemplateHost::requireConstraint($candidate)],
            'repositories' => [['type' => 'path', 'url' => $source, 'options' => ['symlink' => false, 'versions' => ['particle-academy/fancy-template' => 'dev-main']]]],
            'minimum-stability' => 'dev', 'prefer-stable' => true, 'config' => ['allow-plugins' => false]];
        if ($expression !== null) {
            $manifest['require'][ExpressionCandidate::COMPOSER] = TemplateHost::requireConstraint($expression);
            $manifest['repositories'][] = ['type' => 'path', 'url' => str_replace('\\', '/', $expression['path']),
                'options' => ['symlink' => false, 'versions' => [ExpressionCandidate::COMPOSER => 'dev-main']]];
        }

        return $manifest;
    }

    private function command(array $command, string $cwd, string $directory): void
    {
        $process = new Process($command, $cwd, KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']), null, (int) config('lab.screens_template.build_timeout'));
        $process->run();
        File::append($directory.'/build.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The saved-screen fixture did not build; see build.log.');
        }
    }
}
