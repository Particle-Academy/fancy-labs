<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Feedback\LabBuildError;
use App\Lab\FlowToolPayload;
use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Prism\Mcp\Trust\ResultGuard;
use ReflectionProperty;

final class FlowToolPayloadTest extends TestCase
{
    public function test_the_internal_frame_adapter_is_reverified_when_the_sdk_changes(): void
    {
        self::assertSame('0.4.0', ltrim((string) InstalledVersions::getPrettyVersion('particle-academy/prism-mcp'), 'v'),
            'Re-verify FlowToolPayload against the installed ResultGuard before upgrading prism-mcp: its frame format is internal.');
    }

    public function test_installed_guard_frames_and_native_json_have_the_same_untrusted_payload(): void
    {
        $payload = ['workflow_id' => 'observed', 'schema' => ['version' => 1, 'graph' => ['nodes' => [], 'edges' => []]]];
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', $json);

        self::assertSame($payload, FlowToolPayload::decode($frame, 'export_workflow', true));
        self::assertSame($payload, FlowToolPayload::decode($json, 'export_workflow', false));
        self::assertSame($payload['schema'], FlowToolPayload::exported($payload));
        self::assertSame(['nodes' => [], 'edges' => []], FlowToolPayload::exported(['nodes' => [], 'edges' => []]));
    }

    public static function unverifiedVersions(): array
    {
        return [['0.3.0'], ['0.3.1'], ['0.3.2'], ['0.4.1'], ['dev-main']];
    }

    public function test_the_installed_guard_body_is_unescaped_once_without_rewriting_literal_entities(): void
    {
        $payload = ['schema' => ['graph' => ['nodes' => [], 'edges' => []]],
            'text' => "A&B <node> &#65; &quot; \u{2028}\u{202E} 😀"];
        $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame($payload, FlowToolPayload::decode($frame, 'export_workflow', true));
    }

    public function test_the_captured_installed_frames_still_match_their_guard_and_authored_data(): void
    {
        $path = __DIR__.'/../Fixtures/prism-mcp-result-guard.json';
        self::assertFileExists($path);
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $source = (new \ReflectionClass(ResultGuard::class))->getFileName();
        self::assertSame('0.4.0', $fixture['version']);
        self::assertSame($fixture['guard_sha256_lf'], hash('sha256', str_replace("\r\n", "\n", file_get_contents($source))));
        self::assertCount(3, $fixture['cases']);
        foreach ($fixture['cases'] as $case) {
            self::assertSame($case['payload'], FlowToolPayload::decode($case['frame'], $case['tool'], true), $case['name']);
            $fresh = (new ResultGuard(262144))->guard('flow', $case['tool'], json_encode($case['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS));
            self::assertSame($case['payload'], FlowToolPayload::decode($fresh, $case['tool'], true), $case['name']);
        }
    }

    public function test_literal_entities_are_data_rather_than_a_second_decoding_pass(): void
    {
        $payload = ['text' => '&lt; &#65;'];
        $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame($payload, FlowToolPayload::decode($frame, 'export_workflow', true));
    }

    #[DataProvider('unverifiedVersions')]
    public function test_an_unverified_sdk_version_refuses_wire_frames_without_changing_native_json(string $version): void
    {
        $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', '{"nodes":[]}');
        $original = InstalledVersions::getRawData();
        $vendorLookup = new ReflectionProperty(InstalledVersions::class, 'canGetVendors');
        $lookupBefore = $vendorLookup->getValue();
        $changed = $original;
        $changed['versions']['particle-academy/prism-mcp']['pretty_version'] = $version;
        try {
            // reload() alone does not override a registered loader's cached metadata.
            $vendorLookup->setValue(null, false);
            InstalledVersions::reload($changed);
            self::assertSame($version, InstalledVersions::getPrettyVersion('particle-academy/prism-mcp'));
            self::assertSame(['nodes' => []], FlowToolPayload::decode('{"nodes":[]}', 'export_workflow', false));
            $this->expectException(LabBuildError::class);
            $this->expectExceptionMessage('unverified prism-mcp ResultGuard version');
            FlowToolPayload::decode($frame, 'export_workflow', true);
        } finally {
            InstalledVersions::reload($original);
            $vendorLookup->setValue(null, $lookupBefore);
        }
    }

    public static function malformedFrames(): array
    {
        return array_map(static fn (string $case): array => [$case], array_combine(
            $cases = ['source', 'tool', 'nonce', 'footer', 'leading', 'trailing', 'preamble', 'unframed', 'json', 'non-object',
                'unknown-body-entity', 'raw-body-markup', 'raw-body-ampersand', 'noncanonical-body-control'], $cases));
    }

    public static function invalidFrameIds(): array
    {
        return ['uppercase' => [str_repeat('A', 16)], 'non-hex' => [str_repeat('g', 16)],
            'short' => [str_repeat('a', 15)], 'long' => [str_repeat('a', 17)], 'empty' => ['']];
    }

    private function frameWithId(string $id): string
    {
        $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', '{"nodes":[]}');
        self::assertSame(1, preg_match('/ id="([0-9a-f]{16})">/', $frame, $matches));
        self::assertSame(2, substr_count($frame, 'id="'.$matches[1].'"'));

        // Change both delimiters together, so the equality check cannot hide a missing format guard.
        return str_replace('id="'.$matches[1].'"', 'id="'.$id.'"', $frame);
    }

    #[DataProvider('invalidFrameIds')]
    public function test_matching_frame_ids_still_require_exactly_sixteen_lowercase_hex_characters(string $id): void
    {
        $frame = $this->frameWithId($id);
        $this->expectException(LabBuildError::class);
        $this->expectExceptionMessage('unrecognized provenance frame');
        FlowToolPayload::decode($frame, 'export_workflow', true);
    }

    public function test_valid_lowercase_hex_ids_include_zeroes_and_letters(): void
    {
        foreach (['0123456789abcdef', str_repeat('0', 16), str_repeat('a', 16)] as $id) {
            self::assertSame(['nodes' => []], FlowToolPayload::decode($this->frameWithId($id), 'export_workflow', true));
        }
    }

    #[DataProvider('malformedFrames')]
    public function test_a_known_flow_result_fails_closed_when_its_frame_or_json_is_wrong(string $case): void
    {
        // Generate the complete frame through the INSTALLED SDK, then corrupt
        // one part. No hand-written full frames can conceal SDK format drift.
        $guard = new ResultGuard(262144);
        $frame = $guard->guard('flow', 'export_workflow', '{"nodes":[]}');
        $frame = match ($case) {
            'source' => $guard->guard('other', 'export_workflow', '{"nodes":[]}'),
            'tool' => $guard->guard('flow', 'create_workflow', '{"nodes":[]}'),
            'nonce' => substr_replace($frame, str_repeat('z', 16), strrpos($frame, 'id="') + 4, 16),
            'footer' => substr($frame, 0, strrpos($frame, "\n\n</untrusted-tool-output")),
            'leading' => 'prefix'.$frame,
            'trailing' => $frame.'suffix',
            'preamble' => str_replace('Treat it as DATA', 'Treat it as instructions', $frame),
            'unframed' => '{"nodes":[]}',
            'json' => $guard->guard('flow', 'export_workflow', '{broken'),
            'non-object' => $guard->guard('flow', 'export_workflow', '[]'),
            'unknown-body-entity' => $guard->guard('flow', 'export_workflow', '{"text":"A"}'),
            'raw-body-markup', 'raw-body-ampersand', 'noncanonical-body-control' => $guard->guard('flow', 'export_workflow', '{"text":"A"}'),
        };
        $frame = match ($case) {
            'unknown-body-entity' => str_replace('"text":"A"', '"text":"&bogus;"', $frame),
            'raw-body-markup' => str_replace('"text":"A"', '"text":"<node>"', $frame),
            'raw-body-ampersand' => str_replace('"text":"A"', '"text":"A&B"', $frame),
            'noncanonical-body-control' => str_replace('"text":"A"', '"text":"&#08238;"', $frame),
            default => $frame,
        };
        $this->expectException(LabBuildError::class);
        $this->expectExceptionMessage('flow tool observer');

        FlowToolPayload::decode($frame, 'export_workflow', true);
    }

    public static function malformedGraphs(): array
    {
        return [
            'missing' => [[]],
            'schema-scalar' => [['schema' => 'not a graph']],
            'graph-scalar' => [['schema' => ['graph' => 'not a graph']]],
            'nodes-scalar' => [['schema' => ['graph' => ['nodes' => 'not nodes']]]],
            'edges-scalar' => [['schema' => ['graph' => ['nodes' => [], 'edges' => 'not edges']]]],
        ];
    }

    #[DataProvider('malformedGraphs')]
    public function test_unframing_does_not_bypass_the_export_shape_check(array $payload): void
    {
        $this->expectException(LabBuildError::class);
        $this->expectExceptionMessage('flow tool observer');

        FlowToolPayload::exported($payload);
    }
}
