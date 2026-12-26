<?php

declare(strict_types=1);

use App\Lab\Heuristics\CollectorBrief;
use App\Lab\Heuristics\CollectorConformance;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            $brief = CollectorBrief::get();
            $current = $tests->findBySlug($brief['slug']);
            if ($current === null || $current['structural'] === $brief['structural']) {
                return;
            }
            $legacy = str_replace("\n".CollectorConformance::REQUIREMENT, '', $brief['structural']);
            if ($current['status'] !== LabTests::STATUS_APPROVED || $current['structural'] !== $legacy) {
                throw new RuntimeException('The collector has different authored expectations; review before amending.');
            }
            $old = LabTests::specOf($current);
            $spec = new TestSpec(lab: $old->lab, title: $old->title, brief: $old->brief, structural: $brief['structural'],
                semantic: $brief['semantic'], kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause,
                referenceIds: $old->referenceIds, input: $old->input);
            $revised = $tests->amend($current['id'], $spec, 'Add the five published shared collector browser rows with explicit completeness and own-code execution.');
            $tests->requestApproval($revised['id']);
        });
    }

    public function down(): void
    {
        // Keep approved words, runs and the amendment audit history.
    }
};
