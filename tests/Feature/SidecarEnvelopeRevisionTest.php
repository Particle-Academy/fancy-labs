<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SidecarEnvelopeRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_envelope_amendment_keeps_approved_history_and_requests_a_new_approval_once(): void
    {
        $tests = new LabTests;
        $brief = SidecarBriefs::find('sidecar-auth-python-v1');
        $current = $tests->findBySlug($brief['slug']);
        $paragraphs = array_values(array_filter(explode("\n", $brief['structural']), static fn (string $line): bool => str_starts_with($line, '- missing, tampered,')));
        $legacyParagraph = '- missing, tampered, wrong-audience, expired, replayed: 401 with reason missing, bad_signature, wrong_audience, expired and replayed respectively, in the JSON body and in WWW-Authenticate, with Cache-Control no-store; the sidecar handler never ran and NO body byte had reached the application when the response started, although every one of these requests carried a body; the sidecar log names the reason.';
        $legacyStructural = str_replace($paragraphs[0], $legacyParagraph, $brief['structural']);
        $legacy = $tests->amend($current['id'], new TestSpec(
            lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $legacyStructural, semantic: $brief['semantic'], kind: 'sidecar',
        ), 'Fixture for the legacy service-token contract.');
        $tests->requestApproval($legacy['id']);
        $tests->approveAsAgent($legacy['id'], 'test', 'legacy fixture');
        $before = DB::table('lab_test_amendments')->count();
        $migrationPath = database_path('migrations/2026_11_18_000800_amend_sidecar_refusal_envelope.php');
        if (is_file($migrationPath)) {
            (require $migrationPath)->up();
        }

        $revised = $tests->findBySlug($brief['slug']);
        $this->assertNotSame($legacy['id'], $revised['id']);
        $this->assertSame($legacy['id'], $revised['supersedes_id']);
        $this->assertSame($legacy['revision'] + 1, $revised['revision']);
        $this->assertSame('awaiting_approval', $revised['status']);
        $this->assertSame($brief['structural'], $revised['structural']);
        $old = $tests->find($legacy['id']);
        $this->assertSame('superseded', $old['status']);
        $this->assertSame($legacy['structural'], $old['structural']);
        $this->assertSame($legacy['digest'], $old['digest']);
        $this->assertSame(SidecarRunner::REFERENCE, (new TestLanes)->forTest($revised['id'])[0]['reference']);
        $this->assertSame($before + 1, DB::table('lab_test_amendments')->count());

        (require $migrationPath)->up();
        $this->assertSame($revised['id'], $tests->findBySlug($brief['slug'])['id']);
        $this->assertSame($before + 1, DB::table('lab_test_amendments')->count());
    }
}
