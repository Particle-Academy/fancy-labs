<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Overseer\Chat\PrismOverseerHarness;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\AgentResponse;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\TestCase;

final class PrismOverseerResumeTest extends TestCase
{
    use RefreshDatabase;

    public static function endings(): array
    {
        return array_combine(
            array_map(static fn (FinishReason $reason): string => $reason->value, FinishReason::cases()),
            array_map(static fn (FinishReason $reason): array => [$reason], FinishReason::cases()),
        );
    }

    #[DataProvider('endings')]
    public function test_the_real_prism_adapter_preserves_the_resumed_provider_ending(FinishReason $reason): void
    {
        Http::preventStrayRequests();
        $session = Mockery::mock(Session::class);
        $session->shouldReceive('usingMode')->once()->with('overseer')->andReturnSelf();
        $session->shouldReceive('decide')->once()->withArgs(function (array $decisions): bool {
            $this->assertCount(2, $decisions);
            $this->assertContainsOnlyInstancesOf(ToolApprovalResponse::class, $decisions);
            $this->assertSame(['first', 'second'], array_column($decisions, 'approvalId'));
            $this->assertSame([true, false], array_column($decisions, 'approved'));

            return true;
        })->andReturn(new AgentResponse('resume-fixture', TextResponseFake::make()->withText('A resumed reply.')->withFinishReason($reason)));
        PrismHarness::shouldReceive('session')->once()->withArgs(static fn (User $user, string $scope): bool => $user->email === 'overseer@flabs.local' && $scope === PrismOverseerHarness::SCOPE)->andReturn($session);

        $result = (new PrismOverseerHarness)->decide(['first' => true, 'second' => false]);

        $this->assertArrayHasKey('finishReason', $result, 'The adapter must not discard how the resumed provider reply ended.');
        $this->assertSame($reason, $result['finishReason']);
        $this->assertSame('A resumed reply.', $result['text']);
        $this->assertSame([], $result['pending']);
    }
}
