<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Cowork\NeutralCoworkBriefs;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class NeutralCoworkBriefsTest extends TestCase
{
    use RefreshDatabase;

    public function test_changed_approved_words_get_a_new_unapproved_revision_with_original_words_preserved(): void
    {
        $tests = new LabTests;
        $current = $tests->findBySlug('cowork-laravel-v2');
        // Model a deployed approved definition with deployment-specific prose.
        $legacyWords = $current['brief'].' A consumer-specific demonstration.';
        $extraChecks = $current['structural']."\nAn additional approved host check stays required.";
        DB::table('lab_tests')->where('id', $current['id'])->update(['brief' => $legacyWords, 'structural' => $extraChecks, 'digest' => str_repeat('d', 64)]);
        config(['local_deployment.data.terminology' => ['consumer-specific demonstration' => 'mirrored demonstration']]);
        $original = DB::table('lab_tests')->find($current['id']);
        NeutralCoworkBriefs::revise();
        $next = $tests->findBySlug('cowork-laravel-v2');
        $this->assertSame('awaiting_approval', $next['status']);
        $this->assertSame($current['revision'] + 1, $next['revision']);
        $this->assertSame($current['id'], $next['supersedes_id']);
        $this->assertSame($extraChecks, $next['structural'], 'renaming cannot drop checks added by later approved revisions');
        $this->assertStringContainsString('mirrored demonstration', $next['brief']);
        $old = DB::table('lab_tests')->find($current['id']);
        $this->assertSame($original->brief, $old->brief);
        $this->assertSame($original->digest, $old->digest);
        $this->assertSame($original->structural, $old->structural);
        $this->assertSame($original->semantic, $old->semantic);
        $this->assertSame('superseded', $old->status);
        $this->assertSame(1, DB::table('lab_test_amendments')->where('from_test_id', $current['id'])->where('to_test_id', $next['id'])->count());
        NeutralCoworkBriefs::revise();
        $this->assertSame($next['id'], $tests->findBySlug('cowork-laravel-v2')['id']);
        $this->assertSame(1, DB::table('lab_test_amendments')->where('from_test_id', $current['id'])->count());
    }
}
