<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use ReflectionClass;
use Tests\TestCase;

/**
 * A build may use the whole lane timeout, so its session lock has to last longer.
 *
 * At 300 s, runs 2306 and 2307 lost their locks after 320 s of paid building and
 * were never judged.
 */
final class HarnessLockOutlastsALaneTest extends TestCase
{
    public function test_the_default_lock_is_longer_than_a_lane_may_run(): void
    {
        $lane = (new ReflectionClass(RunLaneJob::class))->getDefaultProperties()['timeout'];

        $this->assertGreaterThan($lane, config('prism-harness.agent.lock_ttl'));
    }
}
