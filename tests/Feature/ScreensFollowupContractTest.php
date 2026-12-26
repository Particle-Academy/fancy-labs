<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensChecks;
use Tests\TestCase;

final class ScreensFollowupContractTest extends TestCase
{
    public static function observed(): array
    {
        $driver = ScreensReviewContractTest::observed();
        $driver['observations']['thumbnails'] = ['ids' => ['alpha', 'beta', 'document'],
            'titles' => ['Renamed', 'Beta', 'Document'], 'frames' => 3, 'active' => 'beta'];
        $driver['observations']['shared_store'] = [
            ['first' => true, 'second' => false, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
            ['first' => false, 'second' => true, 'registered' => true, 'value' => 'Bob', 'hook_value' => 'Bob'],
        ];

        return $driver;
    }

    public function test_both_new_observations_are_required_in_addition_to_the_original_twenty_four(): void
    {
        $result = ScreensChecks::evaluate(self::observed());
        self::assertSame([], $result['failures']);
        self::assertCount(26, $result['steps']);
    }

    public function test_a_thumbnail_switcher_that_renders_nothing_cannot_pass_on_the_tab_header(): void
    {
        $driver = self::observed();
        $driver['observations']['thumbnails'] = ['ids' => [], 'titles' => [], 'frames' => 0, 'active' => null];
        self::assertContains('switcher-thumbnails', array_column(ScreensChecks::evaluate($driver)['failures'], 'check'));
    }

    public function test_either_shared_registration_can_leave_without_removing_the_remaining_owner(): void
    {
        foreach ([0, 1] as $owner) {
            $driver = self::observed();
            $driver['observations']['shared_store'][$owner]['registered'] = false;
            $driver['observations']['shared_store'][$owner]['value'] = null;
            $driver['observations']['shared_store'][$owner]['hook_value'] = null;
            self::assertContains('shared-store-lifetime', array_column(ScreensChecks::evaluate($driver)['failures'], 'check'), 'departing owner '.$owner);
        }
    }
}
