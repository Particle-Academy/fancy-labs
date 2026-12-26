<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\KnownRed;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\FindingsFixture;
use Tests\TestCase;

/**
 * An approved test is frozen. `amend()` is the one way its words change: an
 * AUDITED new revision, for a recorded reason, that supersedes it and keeps its
 * slug, lanes, benchmark membership and any known-red mark. It lands as a draft
 * and goes through approval like any other revision.
 *
 * First use (owner, 2026-11-12): the Map island leaves four kit briefs while
 * Leaflet is replaced by the kit's own map engine.
 */
final class AmendApprovedTestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FindingsFixture::install();
    }

    public function test_an_approved_test_is_amended_into_a_new_audited_revision(): void
    {
        $tests = new LabTests;
        $old = $this->approved('Bakery', 'Must use: a map; a gallery.');
        (new Benchmarks)->save('kit', 'Kit', [$old['id']]);

        $new = $tests->amend($old['id'], $this->spec('Bakery', 'Must use: a gallery.'), 'Map removed: own engine coming (K16).');

        $this->assertSame('draft', $new['status']);
        $this->assertSame((int) $old['revision'] + 1, (int) $new['revision']);
        $this->assertSame('Must use: a gallery.', $new['brief']);
        $this->assertSame('superseded', $tests->find($old['id'])['status']);

        // It is still the same test, named the same way, run the same way.
        $this->assertSame($new['id'], $tests->findBySlug('bakery-kit')['id']);
        $this->assertSame(['php', 'reference', 'kit-v1'], array_map(fn (array $l) => [$l['runtime'], $l['builder'], $l['reference']], (new TestLanes)->forTest($new['id']))[0]);
        $this->assertSame([$new['id']], (new Benchmarks)->find('kit')['tests']);

        $audit = DB::table('lab_test_amendments')->get();
        $this->assertCount(1, $audit);
        $this->assertSame($old['id'], (int) $audit[0]->from_test_id);
        $this->assertSame($new['id'], (int) $audit[0]->to_test_id);
        $this->assertSame('bakery-kit', $audit[0]->slug);
        $this->assertSame($old['digest'], $audit[0]->from_digest);
        $this->assertSame($new['digest'], $audit[0]->to_digest);
        $this->assertSame('Map removed: own engine coming (K16).', $audit[0]->reason);
        $this->assertSame(KnownRed::actor(), $audit[0]->actor);
    }

    public function test_an_amendment_needs_a_reason_and_a_current_approved_test(): void
    {
        $tests = new LabTests;
        $old = $this->approved('Bakery', 'Must use: a map.');

        try {
            $tests->amend($old['id'], $this->spec('Bakery', 'x'), '  ');
            $this->fail('amended without a reason');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $tests->amend($old['id'], $this->spec('Bakery', 'y'), 'first');
        $this->expectException(RuntimeException::class);
        $tests->amend($old['id'], $this->spec('Bakery', 'z'), 'second, against the superseded revision');
    }

    public function test_a_known_red_mark_follows_the_amendment(): void
    {
        $old = $this->approved('Bakery', 'Must use: a map.');
        (new KnownRed)->mark($old['id'], 'S11', 'Long tokens.');

        $new = (new LabTests)->amend($old['id'], $this->spec('Bakery', 'Must use: a gallery.'), 'Map removed.');

        $this->assertSame('S11', (new KnownRed)->find($new['id'])['finding_id']);
    }

    private function spec(string $title, string $brief): TestSpec
    {
        return new TestSpec(lab: 'sites', title: $title, brief: $brief, structural: 's', semantic: 'm', kind: 'site');
    }

    /** @return array<string,mixed> */
    private function approved(string $title, string $brief): array
    {
        $tests = new LabTests;
        $test = $tests->draft($this->spec($title, $brief), 'builtin');
        DB::table('lab_tests')->where('id', $test['id'])->update(['slug' => 'bakery-kit']);
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'kit-v1']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }
}
