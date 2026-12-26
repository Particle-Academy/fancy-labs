<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\ReferenceTarget;
use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;

/**
 * One stored judgment of today's premium-v3 reference, so a builder page has a
 * target to be held to (owner ruling q_940013cf). Without one a builder lane is
 * `unjudged`, as it is in a lab that has never judged its reference.
 */
final class PremiumReferenceFixture
{
    public static function seed(int $every = 80, string $judge = 'claude-sonnet-5-5'): int
    {
        $runId = DB::table('lab_runs')->insertGetId(['test_id' => (new LabTests)->findBySlug('saas-landing-site')['id'], 'lab' => 'sites',
            'digest' => str_repeat('a', 64), 'lane_order' => '[]', 'state' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        $site = ['judged' => true, 'score' => (float) $every, 'gates_hit' => [], 'review_model' => $judge,
            'dimensions' => array_fill_keys(['brief_fit', 'visual_design', 'responsive', 'accessibility', 'editability'], $every)];
        $laneId = DB::table('lab_lanes')->insertGetId(['run_id' => $runId, 'position' => 0, 'runtime' => 'php', 'harness' => 'php', 'provider' => 'anthropic',
            'model' => '', 'builder' => 'reference', 'reference' => ReferenceTarget::REFERENCE, 'status' => 'clean',
            'report' => json_encode(['site' => $site]), 'created_at' => now(), 'updated_at' => now()]);
        $doc = json_encode(ImageReferencePagesV3::document(ReferenceTarget::REFERENCE));
        DB::table('site_pages')->insert(['lane_id' => $laneId, 'session_json' => '{}', 'document_json' => $doc, 'finished_document_json' => $doc,
            'created_at' => now(), 'updated_at' => now()]);

        return $laneId;
    }
}
