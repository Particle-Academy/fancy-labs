<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PhpRuntimeFloorTest extends TestCase
{
    public function test_both_platforms_apply_the_same_per_minor_patched_floor(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');
        preg_match_all('/- name: Floor PHP[^\r\n]*\r?\n\s+run: php -r \'([^\r\n]*)\'/', $yaml, $matches);
        $this->assertCount(2, $matches[1]);
        $this->assertSame($matches[1][0], $matches[1][1]);
        foreach (['8.2.34' => 1, '8.2.35' => 0, '8.3.35' => 1, '8.3.36' => 0, '8.4.26' => 1, '8.4.27' => 0, '8.5.11' => 1, '8.5.12' => 0, '8.6.0' => 0] as $version => $expected) {
            $process = new Process([PHP_BINARY, '-r', $matches[1][0], $version]);
            $process->setTimeout(5)->run();
            $this->assertSame($expected, $process->getExitCode(), $version.': '.$process->getOutput());
        }
    }
}
