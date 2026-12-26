<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Coverage;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\KindId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every node kind that CAN be covered is committed to by an approved flow test.
 *
 * ## Why this is a test and not a hope
 *
 * The universe comes from the LIVE registry and the commitments come from the
 * flow lab's approved tests -- the ones flabs ships with and the ones a person
 * approved -- and this compares them. A new node kind, ours or a host's, turns
 * this red until a test commits to it, rather than appearing as a quietly
 * smaller denominator.
 */
final class FlowCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_approved_tests_commit_to_every_coverable_kind(): void
    {
        $uncommitted = array_values(array_diff((new Coverage)->universe(), (new LabTests)->committedKinds()));

        $this->assertSame(
            [],
            $uncommitted,
            "These node kinds exist in the registry and no approved flow test commits to using them:\n  "
            .implode("\n  ", $uncommitted)
            ."\n\nThe lab's green light means \"every kind has been built with successfully\". A kind "
            .'nothing exercises makes that claim smaller without making it look smaller. Write a test, or -- if '
            .'it genuinely cannot be covered by building and running -- add it to Coverage::UNCOVERABLE WITH A '
            .'REASON, so the denominator stays visible.',
        );
    }

    public function test_no_test_commits_to_a_kind_that_does_not_exist(): void
    {
        // A test naming a renamed or removed kind would fail at run time as "the
        // agent did not use the required kind", which reads as an agent failure
        // and is not one.
        $known = array_map(static fn ($kind): string => KindId::bare($kind->name), app(NodeKindRegistry::class)->all());

        foreach ((new LabTests)->forLab(TestSpec::LAB_FLOW) as $test) {
            foreach ($test['must_use_kinds'] as $kind) {
                $this->assertContains($kind, $known, "Test #{$test['id']} requires `{$kind}`, which the registry does not publish.");
            }
        }
    }

    public function test_uncoverable_kinds_carry_a_stated_reason(): void
    {
        foreach (Coverage::UNCOVERABLE as $kind => $reason) {
            $this->assertNotEmpty(trim($reason), "`{$kind}` is excluded from coverage with no reason given.");
        }
    }
}
