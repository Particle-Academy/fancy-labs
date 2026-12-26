<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use JsonException;
use RuntimeException;

/** Source integrity for this one retained consumer, separate from global host policy. */
final class ScreensSources
{
    public const FILE = 'screens-source.json';

    public static function record(string $dir, array $info): array
    {
        if (file_exists($dir.'/'.self::FILE) || is_link($dir.'/'.self::FILE)
            || file_exists($dir.'/.fixture.json') || is_link($dir.'/.fixture.json')) {
            throw new RuntimeException('A screens source record cannot be resealed; construct a new fixture.');
        }
        $bytes = json_encode(['v' => 1, 'build' => $info, 'sources' => self::snapshot($dir, $info)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $handle = fopen($dir.'/'.self::FILE, 'x');
        if ($handle === false) {
            throw new RuntimeException('Cannot create the screens source record.');
        }
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Cannot preserve the complete screens source record.');
            }
        } finally {
            fclose($handle);
        }

        return array_replace($info, ['source_proof' => hash('sha256', $bytes)]);
    }

    public static function verify(string $dir): void
    {
        $safe = new SafePaths($dir);
        foreach ([self::FILE, '.fixture.json'] as $name) {
            if ($safe->contained($dir.'/'.$name) === null || ! is_file($dir.'/'.$name)) {
                throw new RuntimeException('The screens source proof or build record is missing or linked.');
            }
        }
        $bytes = (string) file_get_contents($dir.'/'.self::FILE);
        $proof = self::decode($bytes);
        $info = self::decode((string) file_get_contents($dir.'/.fixture.json'));
        if (($proof['v'] ?? null) !== 1 || ! is_array($proof['build'] ?? null) || ! is_array($proof['sources'] ?? null)
            || ($info['source_proof'] ?? null) !== hash('sha256', $bytes)) {
            throw new RuntimeException('The screens source proof does not match its build record.');
        }
        unset($info['source_proof']);
        if ($info !== $proof['build']) {
            throw new RuntimeException('The screens build record changed after construction.');
        }
        if (self::snapshot($dir, $info) !== $proof['sources']) {
            throw new RuntimeException('The screens source bytes changed after construction; package credit refused.');
        }
    }

    private static function decode(string $bytes): array
    {
        try {
            $value = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('The screens source proof or build record is invalid JSON.', previous: $error);
        }
        if (! is_array($value)) {
            throw new RuntimeException('The screens source proof or build record is not an object.');
        }

        return $value;
    }

    private static function snapshot(string $dir, array $info): array
    {
        if (! is_dir($dir) || SafePaths::isLink($dir)) {
            throw new RuntimeException('The screens source directory is missing or linked.');
        }
        $safe = new SafePaths($dir);
        $result = [];
        $names = ['package.json', 'package-lock.json', 'ssr.mjs', 'vite.config.mjs', 'dependency-guard.mjs'];
        if (isset($info['adapter_modules_sha256'])) {
            $names = [...$names, 'adapter/package.json', 'adapter/package-lock.json', 'adapter/ssr.mjs', 'adapter/dependency-guard.mjs'];
        }
        foreach ($names as $name) {
            if ($safe->contained($dir.'/'.$name) === null || ! is_file($dir.'/'.$name)) {
                throw new RuntimeException('A screens source input is missing or linked: '.$name);
            }
            $result[$name] = hash_file('sha256', $dir.'/'.$name);
        }
        $candidate = $info['candidate'] ?? [];
        if (($candidate['name'] ?? null) !== ScreensPackages::NAME) {
            throw new RuntimeException('The screens source record has no selected package identity.');
        }
        foreach (['app', 'dist'] as $name) {
            $result[$name] = (new FixtureCandidateHistory($dir))->snapshot(['ecosystem' => 'npm', 'kind' => 'isolated-npm',
                'name' => $candidate['name'], 'commit' => $candidate['commit'] ?? null, 'path' => $dir.'/'.$name])['sha256'];
        }

        return $result;
    }
}
