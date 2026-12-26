<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\NpmPackOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NpmPackOutputTest extends TestCase
{
    private const ENTRY = ['name' => '@scope/canary', 'version' => '1.0.0', 'filename' => 'scope-canary-1.0.0.tgz', 'integrity' => 'sha512-x', 'files' => [['path' => 'package.json']]];

    /** @return array<string,array{array<mixed>}> */
    public static function shapes(): array
    {
        return ['npm 11 list' => [[self::ENTRY]], 'npm 12 object keyed by name' => [['@scope/canary' => self::ENTRY]]];
    }

    /** @param array<mixed> $printed */
    #[DataProvider('shapes')]
    public function test_both_npm_shapes_read_as_the_same_list(array $printed): void
    {
        $json = json_encode($printed, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        $this->assertSame([self::ENTRY], NpmPackOutput::entries($json));
        $this->assertSame([self::ENTRY], NpmPackOutput::entries("> build\n[\n{\nnot json\n".$json."\n"));
    }

    public function test_other_json_objects_are_not_a_pack_result(): void
    {
        $this->assertNull(NpmPackOutput::entries('{"error":{"code":"E404","name":"NotFound"}}'));
        $this->assertNull(NpmPackOutput::entries('{"@scope/other":{"name":"@scope/canary"}}'));
        $this->assertNull(NpmPackOutput::entries('{"@scope/canary":"1.0.0"}'));
        $this->assertNull(NpmPackOutput::entries('no json here'));
    }
}
