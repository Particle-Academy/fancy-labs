<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatGraphCandidate;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class AgentChatGraphLockTest extends TestCase
{
    public function test_the_receipt_lists_only_the_selected_graph_change(): void
    {
        $before = $this->lock();
        $after = $before;
        $after['packages'][0]['dist'] = ['type' => 'path', 'url' => '/fixture/selected-graph'];
        $difference = AgentChatGraphCandidate::lockDifference($before, $after);
        $this->assertSame(['particle-academy/prism-graph'], array_column($difference, 'name'));
        $this->assertSame('0.4.0', $difference[0]['before']['version']);
        $this->assertSame('0.4.0', $difference[0]['after']['version']);
    }

    #[DataProvider('unrelatedChanges')]
    public function test_unrelated_runtime_or_development_packages_cannot_move(string $fault): void
    {
        $before = $this->lock();
        $after = $before;
        match ($fault) {
            'runtime update' => $after['packages'][1]['version'] = '13.1.0',
            'runtime removal' => array_pop($after['packages']),
            'development update' => $after['packages-dev'][0]['version'] = '2.0.0',
            'new dependency' => $after['packages'][] = ['name' => 'fixture/extra', 'version' => '1.0.0'],
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unrelated');
        AgentChatGraphCandidate::lockDifference($before, $after);
    }

    public static function unrelatedChanges(): array
    {
        return array_map(static fn (string $fault): array => [$fault], ['runtime update', 'runtime removal', 'development update', 'new dependency']);
    }

    public function test_a_missing_graph_cannot_be_recorded_as_a_successful_update(): void
    {
        $before = $this->lock();
        $after = $before;
        array_shift($after['packages']);
        $this->expectException(RuntimeException::class);
        AgentChatGraphCandidate::lockDifference($before, $after);
    }

    private function lock(): array
    {
        return ['packages' => [
            ['name' => 'particle-academy/prism-graph', 'version' => '0.4.0', 'dist' => ['type' => 'zip', 'url' => 'https://example.com/graph.zip']],
            ['name' => 'laravel/framework', 'version' => '13.0.0'],
        ], 'packages-dev' => [['name' => 'fixture/dev-tool', 'version' => '1.0.0']]];
    }
}
