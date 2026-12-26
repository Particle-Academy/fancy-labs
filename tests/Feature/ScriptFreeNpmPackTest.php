<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\ScriptFreeNpmPack;
use RuntimeException;
use Tests\TestCase;

final class ScriptFreeNpmPackTest extends TestCase
{
    public function test_version_is_checked_and_npm_output_is_preserved_without_repacking(): void
    {
        $calls = [];
        $output = [['name' => 'canary', 'filename' => 'canary.tgz', 'integrity' => 'original-npm-integrity']];
        $actual = ScriptFreeNpmPack::run('configured-npm', 'artifacts', function (array $command) use (&$calls, $output): string {
            $calls[] = $command;

            return in_array('--version', $command, true) ? "11.19.1\n" : json_encode($output);
        });
        $this->assertSame($output, $actual);
        $this->assertSame(['configured-npm', '--version'], $calls[0]);
        $this->assertSame(['configured-npm', 'pack', '--json', '--ignore-scripts', '--workspaces=false', '--pack-destination', 'artifacts'], $calls[1]);
        $this->assertCount(2, $calls);
    }

    public function test_a_failed_version_probe_never_falls_back_to_packing(): void
    {
        $calls = [];
        try {
            ScriptFreeNpmPack::run('npm', 'artifacts', function (array $command) use (&$calls): string {
                $calls[] = $command;
                throw new RuntimeException('npm version probe failed');
            });
            $this->fail('A failed probe must refuse.');
        } catch (RuntimeException $error) {
            $this->assertSame('npm version probe failed', $error->getMessage());
        }
        $this->assertSame([['npm', '--version']], $calls);
    }

    public function test_an_empty_version_is_refused_before_packing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('npm (empty version)');
        ScriptFreeNpmPack::run('npm', 'artifacts', static fn (): string => '');
    }
}
