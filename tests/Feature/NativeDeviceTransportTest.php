<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\NativeUi\NativeDeviceProof;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class NativeDeviceTransportTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_public_device_evidence_is_read_without_a_token_and_records_its_source(): void
    {
        [$runs, $jobs] = NativeDeviceProofTest::evidence();
        Http::preventStrayRequests();
        Http::fake(['*/actions/workflows/device.yml/runs*' => Http::response($runs), '*/actions/runs/42/jobs*' => Http::response($jobs)]);
        $proof = NativeDeviceProof::fetch(self::SHA);
        $this->assertSame('pass', $proof['outcome']);
        $this->assertCount(2, $proof['responses']);
        $this->assertSame([200, 200], array_column($proof['responses'], 'status'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'head_sha='.self::SHA) && ! $request->hasHeader('Authorization'));
    }

    public function test_an_unreachable_service_is_unknown_and_never_a_pass(): void
    {
        Http::fake(static fn () => throw new ConnectionException('An invented secret must not enter the report.'));
        $proof = NativeDeviceProof::fetch(self::SHA);
        $this->assertSame('unknown', $proof['outcome']);
        $this->assertStringNotContainsString('invented secret', $proof['reason']);
    }

    public static function unreachableStatuses(): array
    {
        return [[401], [403], [429], [500], [503]];
    }

    #[DataProvider('unreachableStatuses')]
    public function test_an_unverifiable_http_response_is_unknown(int $status): void
    {
        Http::fake(['*' => Http::response('unverifiable', $status)]);
        $this->assertSame('unknown', NativeDeviceProof::fetch(self::SHA)['outcome']);
    }

    public function test_a_missing_workflow_is_a_failure(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Not Found'], 404)]);
        $this->assertSame('fail', NativeDeviceProof::fetch(self::SHA)['outcome']);
    }

    public function test_malformed_json_is_unknown(): void
    {
        Http::fake(['*' => Http::response('{broken', 200)]);
        $this->assertSame('unknown', NativeDeviceProof::fetch(self::SHA)['outcome']);
    }

    public function test_response_bytes_are_bounded(): void
    {
        config(['lab.native_ui.device_response_bytes' => 32]);
        Http::fake(['*' => Http::response(str_repeat('x', 33), 200)]);
        $this->assertSame('fail', NativeDeviceProof::fetch(self::SHA)['outcome']);
    }

    public function test_missing_jobs_do_not_reuse_an_earlier_good_result(): void
    {
        [$runs] = NativeDeviceProofTest::evidence();
        Http::fake(['*/actions/workflows/device.yml/runs*' => Http::response($runs), '*/actions/runs/42/jobs*' => Http::response(['total_count' => 0, 'jobs' => []])]);
        $this->assertSame('fail', NativeDeviceProof::fetch(self::SHA)['outcome']);
    }
}
